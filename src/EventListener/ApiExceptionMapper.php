<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Domain\Order\InvalidOrderTransition;
use App\Domain\Order\OrderNotFound;
use EventSauce\EventSourcing\UnableToPersistMessages;
use Kurrent\Exception\WrongExpectedVersionException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Maps the domain's own exceptions onto API responses. Everything else
 * falls through to the framework's normal error handling.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION)]
final readonly class ApiExceptionMapper
{
    public function __invoke(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();

        $response = match (true) {
            $throwable instanceof OrderNotFound => new JsonResponse(
                ['error' => $throwable->getMessage()],
                404,
            ),
            $throwable instanceof InvalidOrderTransition => new JsonResponse(
                ['error' => $throwable->getMessage()],
                422,
            ),
            // the adapter wraps every persist failure; a wrong expected
            // version underneath is the optimistic-concurrency conflict,
            // anything else is a KurrentDB transport problem
            $throwable instanceof UnableToPersistMessages
                && $throwable->getPrevious() instanceof WrongExpectedVersionException => new JsonResponse(
                ['error' => 'the order changed concurrently; retry'],
                409,
            ),
            $throwable instanceof UnableToPersistMessages => new JsonResponse(
                ['error' => 'the event store is unavailable'],
                503,
            ),
            default => null,
        };

        if ($response !== null) {
            $event->setResponse($response);
        }
    }
}
