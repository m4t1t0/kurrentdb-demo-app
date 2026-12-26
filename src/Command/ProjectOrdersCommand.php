<?php

declare(strict_types=1);

namespace App\Command;

use App\Projection\OrderProjector;
use Kurrent\Amphp\AmphpKurrentClient;
use Kurrent\ReadFilter;
use Kurrent\ReadFilterKind;
use Kurrent\ResolvedEvent;
use Kurrent\SubscriptionLifecycle;
use Kurrent\SubscribeOptions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The projection consumer: a catch-up subscription on `$all`, server-side
 * filtered to `order-` streams (ADR-0004's decided scope), feeding the
 * read model. It runs as its OWN process with its OWN client — never
 * inside a FrankenPHP web worker (ADR-0003).
 *
 * The client is typed CONCRETELY on purpose: the consumer needs the
 * implementation's lifecycle surface (`close()`, upstream ADR-0011) and
 * the CatchupSubscribable capability, none of which belong to the frozen
 * `KurrentClientInterface`.
 *
 * SIGTERM: the handler calls the subscription's own stop() — the
 * sanctioned way out of a consumption loop on the same fiber (upstream
 * kurrentdb-php ADR-0011); close() happens after the loop ends.
 */
#[AsCommand(name: 'app:project:orders', description: 'Project order events from KurrentDB into the read model')]
final class ProjectOrdersCommand extends Command
{
    public function __construct(
        private readonly AmphpKurrentClient $client,
        private readonly OrderProjector $projector,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $start = $this->projector->startPosition();
        $subscription = $this->client->subscribeToAll(SubscribeOptions::all(
            position: $start,
            filter: new ReadFilter(ReadFilterKind::StreamName, ['order'], true),
        ));
        $io->writeln($start === null
            ? 'no checkpoint: replaying $all from the start (streams order-*)'
            : \sprintf('resuming from checkpoint, commit position %d (streams order-*)', $start->commitPosition));

        \pcntl_async_signals(true);
        \pcntl_signal(\SIGTERM, static function () use ($subscription, $io): void {
            $io->writeln('SIGTERM received: stopping the subscription, then closing the client');
            $subscription->stop();
        });

        foreach ($subscription as $event) {
            $this->projector->project($event);
            $io->writeln(\sprintf('%s projected for %s (revision %d)', $event->eventType, $event->streamName, $event->revision));
        }

        $endState = $subscription instanceof SubscriptionLifecycle ? $subscription->endState() : null;
        $this->client->close();
        $io->writeln('client closed (subscription end state: ' . ($endState === null ? 'unknown' : $endState->name) . ')');

        return Command::SUCCESS;
    }
}
