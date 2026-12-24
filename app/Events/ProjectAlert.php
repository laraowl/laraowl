<?php

namespace App\Events;

final readonly class ProjectAlert
{
    public function __construct(
        public int $projectId,
        public string $category,
        public string $title,
        public string $message,
        public array $fields = [],
        public ?string $url = null,
        public ?string $identity = null,
        public ?int $incident = null,
        public bool $adminsOnly = false,
    ) {}
}
