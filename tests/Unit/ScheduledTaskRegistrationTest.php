<?php

namespace Tests\Unit;

use App\Models\ScheduledTask;
use ErrorException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ScheduledTaskRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_enabled_tasks_are_registered_onto_the_schedule(): void
    {
        ScheduledTask::query()->delete();
        ScheduledTask::forceCreate([
            'name' => 'Test Task',
            'command' => 'scheduler:heartbeat',
            'cron_expression' => '30 4 * * *',
            'enabled' => true,
        ]);

        $schedule = new Schedule;
        ScheduledTask::registerAllOnto($schedule);

        $events = $schedule->events();
        $this->assertCount(1, $events);
        $this->assertSame('30 4 * * *', $events[0]->expression);
        $this->assertStringContainsString('scheduler:heartbeat', $events[0]->command);
    }

    /**
     * Found issue 37: two processes registering at once (two `schedule:run`,
     * or parallel tests) could both see no output folder, and the second
     * mkdir() then failed with "File exists". Someone else making the folder
     * first is fine.
     */
    public function test_the_output_folder_made_by_another_process_meanwhile_is_not_an_error(): void
    {
        ScheduledTask::query()->delete();
        ScheduledTask::forceCreate(['name' => 'Test Task', 'command' => 'scheduler:heartbeat', 'cron_expression' => '30 4 * * *', 'enabled' => true]);
        File::partialMock()->shouldReceive('ensureDirectoryExists')->andThrow(new ErrorException('mkdir(): File exists'));
        File::shouldReceive('isDirectory')->with(storage_path('app/schedule-output'))->andReturnTrue();

        $schedule = new Schedule;
        ScheduledTask::registerAllOnto($schedule);

        $this->assertCount(1, $schedule->events());
    }

    public function test_disabled_tasks_are_not_registered(): void
    {
        ScheduledTask::query()->delete();
        ScheduledTask::forceCreate([
            'name' => 'Disabled Task',
            'command' => 'scheduler:heartbeat',
            'cron_expression' => '0 * * * *',
            'enabled' => false,
        ]);

        $schedule = new Schedule;
        ScheduledTask::registerAllOnto($schedule);

        $this->assertCount(0, $schedule->events());
    }
}
