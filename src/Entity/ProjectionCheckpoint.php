<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * The projection consumer's subscription checkpoint: the `$all` commit
 * position up to which a named projection has processed events. The
 * catch-up anchor is INCLUSIVE (client contract), so resuming re-delivers
 * the checkpointed event — harmless, the state function is idempotent.
 */
#[ORM\Entity]
#[ORM\Table(name: 'projection_checkpoints')]
final class ProjectionCheckpoint
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'name', type: 'string', length: 64)]
        public readonly string $name,
        #[ORM\Column(type: 'bigint')]
        private string $position = '0',
    ) {
    }

    public function move(int $commitPosition): void
    {
        // monotonic: a re-delivered event at the same position keeps the
        // checkpoint where it is
        if ($commitPosition > (int) $this->position) {
            $this->position = (string) $commitPosition;
        }
    }

    public function position(): int
    {
        return (int) $this->position;
    }
}
