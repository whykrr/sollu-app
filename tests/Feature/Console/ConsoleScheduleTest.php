<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\StringInput;
use Tests\TestCase;

class ConsoleScheduleTest extends TestCase
{
    public function test_all_scheduled_artisan_commands_and_options_are_valid(): void
    {
        $schedule = $this->app->make(Schedule::class);
        $registeredCommands = Artisan::all();

        $commandEvents = collect($schedule->events())
            ->filter(fn ($event): bool => is_string($event->command) && Str::contains($event->command, 'artisan'));

        $this->assertNotEmpty($commandEvents, 'Expected scheduled artisan commands to be registered.');

        foreach ($commandEvents as $event) {
            $commandString = Str::after($event->command, 'artisan');
            $commandString = trim($commandString, " '\"");

            $tokens = preg_split('/\s+/', $commandString) ?: [];
            $commandName = trim((string) ($tokens[0] ?? ''), "'\"");
            $argumentsString = trim(Str::after($commandString, (string) ($tokens[0] ?? '')));

            if ($commandName === 'telescope:prune' && ! array_key_exists($commandName, $registeredCommands)) {
                continue;
            }

            $this->assertArrayHasKey(
                $commandName,
                $registeredCommands,
                "Scheduled command [{$commandName}] is not registered."
            );

            $definition = $registeredCommands[$commandName]->getDefinition();
            $input = new StringInput($argumentsString);
            $input->bind($definition);
        }
    }

    public function test_broken_production_scheduled_commands_are_not_registered(): void
    {
        $schedule = $this->app->make(Schedule::class);
        $commands = collect($schedule->events())
            ->map(fn ($event): string => (string) $event->command);

        $this->assertFalse(
            $commands->contains(fn (string $cmd): bool => Str::contains($cmd, 'queue:prune-batches')),
            'queue:prune-batches should not be scheduled when job_batches table is not used.'
        );

        $this->assertFalse(
            $commands->contains(fn (string $cmd): bool => Str::contains($cmd, 'pulse:clear --days')),
            'pulse:clear does not support --days option.'
        );
    }
}
