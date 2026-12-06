<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Shared\Ai;

final class AiDestinationDenied extends \DomainException
{
    public function __construct(string $message, private readonly bool $dispatched = false)
    {
        parent::__construct($message, 403);
    }
    public function dispatched(): bool { return $this->dispatched; }
}
