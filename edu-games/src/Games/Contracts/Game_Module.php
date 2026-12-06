<?php
declare(strict_types=1);

namespace EduGames\Games\Contracts;

interface Game_Module {
    public function id(): string;

    /**
     * Games may supply a local /oj-addons/... hubPath for the current user,
     * or null to hide the card. Omit the key for the normal game page.
     *
     * @return array<string, mixed>
     */
    public function definition(): array;
}
