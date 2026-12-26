<?php

declare(strict_types=1);

namespace App\Tests\Projection;

use App\Domain\Order\OrderHandler;
use App\Domain\Order\OrderRepository;
use App\Domain\Order\PayOrder;
use App\Domain\Order\PlaceOrder;
use App\Entity\OrderSummary;
use App\KurrentDb\KurrentDbMessageRepository;
use App\Projection\OrderProjector;
use Doctrine\ORM\EntityManagerInterface;
use Kurrent\Amphp\AmphpKurrentClient;
use Kurrent\ReadFilter;
use Kurrent\ReadFilterKind;
use Kurrent\SubscribeOptions;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * The projection path against the real stores: the projector over a live
 * catch-up subscription (in this process), and the consumer command's
 * SIGTERM lifecycle (a real child process).
 */
final class OrderProjectionTest extends KernelTestCase
{
    private AmphpKurrentClient $client;

    private OrderHandler $handler;

    protected function setUp(): void
    {
        self::bootKernel();
        // keep the read-model schema current (idempotent when already
        // applied). The child runs in the TEST environment explicitly —
        // PHPUnit's <server> APP_ENV does not propagate to grandchildren,
        // and without this the child would boot .env's dev environment
        // (and the dev database) instead.
        $migrate = new Process(['php', 'bin/console', 'doctrine:migrations:migrate', '--no-interaction'], '/app');
        $migrate->setEnv(['APP_ENV' => 'test', 'APP_DEBUG' => '0']);
        $migrate->mustRun();

        $this->client = new AmphpKurrentClient(\getenv('KURRENTDB_URI') ?: 'kurrentdb://kurrentdb:2113?Tls=false');
        $this->handler = new OrderHandler(new OrderRepository(new KurrentDbMessageRepository(
            $this->client,
            [\App\Domain\Order\OrderId::class => 'order'],
        )));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function events_appended_after_the_subscription_starts_reach_the_read_model(): void
    {
        $projectId = $this->handler->place(new PlaceOrder(11.0));
        $handler = $this->handler;
        $projector = static::getContainer()->get(OrderProjector::class);
        self::assertInstanceOf(OrderProjector::class, $projector);

        // fromEnd: no historical replay — only events written AFTER the
        // subscription starts. (A from-start replay would starve a delayed
        // write fiber: the pump drains the buffered backlog continuously
        // and the 0.3s timer never fires. History replay is covered by the
        // consumer test below.)
        $subscription = $this->client->subscribeToAll(SubscribeOptions::all(
            fromEnd: true,
            filter: new ReadFilter(ReadFilterKind::StreamName, ['order'], true),
        ));

        // live writes land while the subscription loop is consuming
        \Amp\async(static function () use ($handler, $projectId): void {
            try {
                \Amp\delay(0.3);
                $handler->place(new PlaceOrder(22.0));
                \Amp\delay(0.3);
                $handler->pay(new PayOrder($projectId->toString(), 'card'));
            } catch (\Throwable $e) {
                \fwrite(\STDERR, "\n[diag] fiber threw: " . $e::class . ': ' . $e->getMessage() . "\n");
                throw $e;
            }
        });

        $deadline = \microtime(true) + 15;
        $paidSeen = false;
        $placedSeen = false;
        $projectStream = 'order-' . $projectId->toString();
        try {
            foreach ($subscription as $event) {
                $projector->project($event);
                // conditions match on the STREAM name — payload keys are
                // snake_cased on the wire (ADR-0002), and the projector
                // decodes event objects instead
                $paidSeen = $paidSeen || ($event->eventType === 'order_paid' && $event->streamName === $projectStream);
                $placedSeen = $placedSeen
                    || ($event->eventType === 'order_placed' && $event->streamName !== $projectStream);
                if ($paidSeen && $placedSeen) {
                    break;
                }
                \microtime(true) < $deadline || self::fail('the live events never arrived');
            }
        } finally {
            // stop()+close() even on failure — an unstopped pump keeps the
            // process alive after the test ends
            $subscription->stop();
            $this->client->close();
        }

        $paid = $this->summary($projectId->toString());
        self::assertNotNull($paid);
        self::assertSame('paid', $paid->status());
        self::assertSame(2, $paid->version());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_consumer_replays_history_and_exits_cleanly_on_sigterm(): void
    {
        $placedId = $this->handler->place(new PlaceOrder(33.0));
        $paidId = $this->handler->place(new PlaceOrder(44.0));
        $this->handler->pay(new PayOrder($paidId->toString(), 'invoice'));

        $process = new Process(['php', 'bin/console', 'app:project:orders'], '/app');
        // the consumer must run in the SAME environment the test reads:
        // test env keeps it on the app_test read model and off the dev
        // profiler (grandchildren do not inherit PHPUnit's <server> env)
        $process->setEnv(['APP_ENV' => 'test', 'APP_DEBUG' => '0']);
        $process->start();
        $consumerOutput = static function () use ($process): string {
            return $process->getOutput() . $process->getErrorOutput();
        };

        $marker = "order_paid projected for order-{$paidId->toString()}";
        $deadline = \microtime(true) + 30;
        while (\microtime(true) < $deadline && !\str_contains($consumerOutput(), $marker)) {
            \usleep(100000);
        }
        $output = $consumerOutput();
        self::assertStringContainsString($marker, $output, "the consumer must have replayed the history; output:\n{$output}");

        $process->signal(\SIGTERM);
        $deadline = \microtime(true) + 30;
        while ($process->isRunning() && \microtime(true) < $deadline) {
            \usleep(100000);
        }
        if ($process->isRunning()) {
            $process->stop(0);
            self::fail("the consumer did not exit on SIGTERM; output:\n" . $consumerOutput());
        }

        $output = $consumerOutput();
        self::assertSame(0, $process->getExitCode(), "the consumer exited cleanly; output:\n{$output}");
        self::assertStringContainsString('SIGTERM received', $output);
        self::assertStringContainsString('client closed', $output);

        $paid = $this->summary($paidId->toString());
        self::assertNotNull($paid);
        self::assertSame('paid', $paid->status());
        $placed = $this->summary($placedId->toString());
        self::assertNotNull($placed);
        self::assertSame('placed', $placed->status());
    }

    private function summary(string $orderId): ?OrderSummary
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em->find(OrderSummary::class, $orderId);
    }
}
