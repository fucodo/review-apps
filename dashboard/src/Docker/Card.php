<?php

declare(strict_types=1);

namespace App\Docker;

use Symfony\Component\HttpFoundation\Request;

/**
 * One dashboard card: all containers (of all variants) of a merge request or a protected branch
 * deployment in one project. Stop / start and log access always cover a whole card.
 */
final readonly class Card
{
    private function __construct(
        public string $type,
        public string $project,
        public string $ref,
    ) {
    }

    /**
     * @param array<mixed> $data {project, mr} or {project, branch}, or {type, project, ref} (token claim)
     */
    public static function fromArray(array $data): ?self
    {
        $project = $data['project'] ?? '';
        if (!\is_string($project) || \strlen($project) > 255) {
            return null;
        }

        if (isset($data['type'], $data['ref'])) {
            [$type, $ref] = [$data['type'], $data['ref']];
        } elseif (isset($data['mr'])) {
            [$type, $ref] = ['mr', $data['mr']];
        } elseif (isset($data['branch'])) {
            [$type, $ref] = ['branch', $data['branch']];
        } else {
            return null;
        }

        if (\is_int($ref)) {
            $ref = (string) $ref;
        }
        if (!\is_string($ref) || '' === $ref || \strlen($ref) > 255) {
            return null;
        }

        return match ($type) {
            'mr' => preg_match('/^[1-9][0-9]{0,9}$/', $ref) ? new self('mr', $project, $ref) : null,
            'branch' => new self('branch', $project, $ref),
            default => null,
        };
    }

    public static function fromQuery(Request $request): ?self
    {
        return self::fromArray(array_filter([
            'project' => $request->query->getString('project'),
            'mr' => $request->query->getString('mr'),
            'branch' => $request->query->getString('branch'),
        ], static fn (string $v): bool => '' !== $v) + ['project' => '']);
    }

    /**
     * Whether an environment from ReviewEnvironmentProvider::fetch() is this card.
     *
     * @param array<string, mixed> $env
     */
    public function matches(array $env): bool
    {
        if ($env['project'] !== $this->project) {
            return false;
        }

        return 'mr' === $this->type
            ? isset($env['mr']) && (string) $env['mr'] === $this->ref
            : isset($env['branch']) && $env['branch'] === $this->ref;
    }

    /**
     * @return array{type: string, project: string, ref: string}
     */
    public function toArray(): array
    {
        return ['type' => $this->type, 'project' => $this->project, 'ref' => $this->ref];
    }

    /**
     * @return array<string, string> query parameters of the logs page
     */
    public function toQuery(): array
    {
        return ['project' => $this->project, $this->type => $this->ref];
    }

    public function label(): string
    {
        return trim(sprintf('%s %s%s', $this->project, 'mr' === $this->type ? '!' : '', $this->ref));
    }
}
