<?php
declare(strict_types=1);

namespace CakeScheduler\Test\TestCase\Command;

use Cake\Collection\Collection;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\Core\Container;
use Cake\Event\EventInterface;
use Cake\TestSuite\TestCase;
use CakeScheduler\Error\SchedulerStoppedException;
use CakeScheduler\Scheduler\Event;
use CakeScheduler\Scheduler\Scheduler;
use Exception;
use Mockery;
use Mockery\LegacyMockInterface;
use TestApp\Command\TestAppCommand;
use TestPlugin\Command\TestPluginCommand;

class ScheduleRunCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;

    protected Scheduler|LegacyMockInterface $scheduler;

    protected function setUp(): void
    {
        parent::setUp();
        // Sets the TestApp namespace to be used instead of App
        $this->setAppNamespace();
        $this->configApplication(
            'TestApp\Application',
            [PLUGIN_TESTS . 'test_app' . DS . 'config'],
        );

        $this->scheduler = Mockery::mock(Scheduler::class, [new Container()])->makePartial();
    }

    public function testRunNoCommand(): void
    {
        $this->scheduler->shouldReceive('dueEvents')
            ->andReturn(new Collection([]));

        $this->mockService(Scheduler::class, function () {
            return $this->scheduler;
        });
        $this->exec('schedule:run');

        $this->assertExitSuccess();
        $this->assertOutputContains('No scheduled commands are ready to run.');
    }

    public function testRunSingleCommand(): void
    {
        $event = new Event(new TestAppCommand(), []);
        $this->scheduler->shouldReceive('dueEvents')
            ->andReturn(new Collection([$event]));

        $this->mockService(Scheduler::class, function () {
            return $this->scheduler;
        });
        $this->exec('schedule:run');

        $this->assertExitSuccess();
        $this->assertOutputContains('Executing [TestApp\\Command\\TestAppCommand]');
        $this->assertOutputContains('Test App Command executed');
    }

    public function testRunMultipleCommands(): void
    {
        $appEvent = new Event(new TestAppCommand(), []);
        $pluginEvent = new Event(new TestPluginCommand(), []);
        $this->scheduler->shouldReceive('dueEvents')
            ->andReturn(new Collection([$appEvent, $pluginEvent]));

        $this->mockService(Scheduler::class, function () {
            return $this->scheduler;
        });
        $this->exec('schedule:run');

        $this->assertExitSuccess();
        $this->assertOutputContains('Executing [TestApp\\Command\\TestAppCommand]');
        $this->assertOutputContains('Test App Command executed');
        $this->assertOutputContains('Executing [TestPlugin\\Command\\TestPluginCommand]');
        $this->assertOutputContains('Test Plugin Command executed');
    }

    public function testRunSingleCommandWithArgsAndOptions(): void
    {
        $event = new Event(new TestAppCommand(), ['somearg', '--myoption=someoption']);
        $this->scheduler->shouldReceive('dueEvents')
            ->andReturn(new Collection([$event]));

        $this->mockService(Scheduler::class, function () {
            return $this->scheduler;
        });
        $this->exec('schedule:run');

        $this->assertExitSuccess();
        $this->assertOutputContains('Executing [TestApp\\Command\\TestAppCommand]');
        $this->assertOutputContains('Test App Command executed');
        $this->assertOutputContains('with arg somearg');
        $this->assertOutputContains('with option someoption');
    }

    public function testRunSingleCommandWhichThrowsException(): void
    {
        $command = new class () extends TestAppCommand {
            public function execute(Arguments $args, ConsoleIo $io): void
            {
                throw new Exception('Test Exception');
            }
        };
        $event = new Event($command, []);
        $this->scheduler->shouldReceive('dueEvents')
            ->andReturn(new Collection([$event]));

        $this->mockService(Scheduler::class, function () {
            return $this->scheduler;
        });
        $this->exec('schedule:run');

        $this->assertExitSuccess();
        $this->assertOutputContains('Executing [TestApp\\Command\\TestAppCommand@anonymous');
        $this->assertErrorContains('Test Exception');
    }

    public function testRunSingleCommandWhichThrowsExceptionAndListenerStopsExecution(): void
    {
        $command = new class () extends TestAppCommand {
            public function execute(Arguments $args, ConsoleIo $io): void
            {
                throw new Exception('Test Exception');
            }
        };
        $event = new Event($command, []);
        $this->scheduler->shouldReceive('dueEvents')
            ->andReturn(new Collection([$event]));
        $this->scheduler->getEventManager()->on('CakeScheduler.errorExecute', function (EventInterface $event) {
            $event->setResult(Scheduler::SHOULD_STOP_EXECUTION);
        });

        $this->mockService(Scheduler::class, function () {
            return $this->scheduler;
        });

        $this->expectException(SchedulerStoppedException::class);
        $this->expectExceptionMessage('Scheduler was stopped by event listener');
        $this->exec('schedule:run');
    }

    public function testRunMultipleCommandsAndLastOneFails(): void
    {
        $appEvent = new Event(new TestAppCommand(), []);
        $pluginEvent = new Event(new TestPluginCommand(), []);
        $failCommand = new class () extends TestAppCommand {
            public function execute(Arguments $args, ConsoleIo $io): void
            {
                throw new Exception('Test Exception');
            }
        };
        $failEvent = new Event($failCommand, []);
        $this->scheduler->shouldReceive('dueEvents')
            ->andReturn(new Collection([$appEvent, $pluginEvent, $failEvent]));

        $this->mockService(Scheduler::class, function () {
            return $this->scheduler;
        });
        $this->exec('schedule:run');

        $this->assertExitSuccess();
        $this->assertOutputContains('Executing [TestApp\\Command\\TestAppCommand]');
        $this->assertOutputContains('Test App Command executed');
        $this->assertOutputContains('Executing [TestPlugin\\Command\\TestPluginCommand]');
        $this->assertOutputContains('Test Plugin Command executed');
        $this->assertOutputContains('Executing [TestApp\\Command\\TestAppCommand@anonymous');
        $this->assertErrorContains('Test Exception');
    }

    public function testRunMultipleCommandsAndFirstOneReturnsErrorCodeStopsExecutionByDefault(): void
    {
        $this->mockService(Scheduler::class, function () {
            return $this->schedulerWithErrorCodeCommand();
        });

        $this->expectException(SchedulerStoppedException::class);
        $this->exec('schedule:run');
    }

    public function testRunMultipleCommandsAndFirstOneReturnsErrorCodeWithoutStopOnCommandError(): void
    {
        Configure::write('CakeScheduler.stopOnCommandError', false);
        $this->mockService(Scheduler::class, function () {
            return $this->schedulerWithErrorCodeCommand();
        });
        $this->exec('schedule:run');

        $this->assertExitSuccess();
        $this->assertOutputContains('Error Command executed');
        $this->assertOutputContains('Test App Command executed');
    }

    public function testRunSingleCommandWhichThrowsExceptionAndListenerStopsExecutionWithoutStopOnCommandError(): void
    {
        Configure::write('CakeScheduler.stopOnCommandError', false);
        $failCommand = new class () extends TestAppCommand {
            public function execute(Arguments $args, ConsoleIo $io): void
            {
                throw new Exception('Test Exception');
            }
        };
        $this->scheduler->shouldReceive('dueEvents')
            ->andReturn(new Collection([new Event($failCommand, []), new Event(new TestAppCommand(), [])]));
        $this->scheduler->getEventManager()->on('CakeScheduler.errorExecute', function (EventInterface $event) {
            $event->setResult(Scheduler::SHOULD_STOP_EXECUTION);
        });
        $this->mockService(Scheduler::class, function () {
            return $this->scheduler;
        });

        $this->expectException(SchedulerStoppedException::class);
        $this->exec('schedule:run');
    }

    /**
     * A scheduler with a command returning CODE_ERROR followed by a successful command.
     */
    protected function schedulerWithErrorCodeCommand(): Scheduler|LegacyMockInterface
    {
        $errorCommand = new class () extends TestAppCommand {
            public function execute(Arguments $args, ConsoleIo $io): int
            {
                $io->info('Error Command executed');

                return self::CODE_ERROR;
            }
        };
        $this->scheduler->shouldReceive('dueEvents')
            ->andReturn(new Collection([new Event($errorCommand, []), new Event(new TestAppCommand(), [])]));

        return $this->scheduler;
    }

    public function testRunMultipleCommandsAndSecondToLastOneFailsAndStopsExecution(): void
    {
        $appEvent = new Event(new TestAppCommand(), []);
        $pluginEvent = new Event(new TestPluginCommand(), []);
        $failCommand = new class () extends TestAppCommand {
            public function execute(Arguments $args, ConsoleIo $io): void
            {
                throw new Exception('Test Exception');
            }
        };
        $failEvent = new Event($failCommand, []);
        $this->scheduler->shouldReceive('dueEvents')
            ->andReturn(new Collection([$appEvent, $failEvent, $pluginEvent]));
        $this->scheduler->getEventManager()->on('CakeScheduler.errorExecute', function (EventInterface $event) {
            $event->setResult(Scheduler::SHOULD_STOP_EXECUTION);
        });

        $this->mockService(Scheduler::class, function () {
            return $this->scheduler;
        });

        $this->expectException(SchedulerStoppedException::class);
        $this->expectExceptionMessage('Scheduler was stopped by event listener');
        $this->exec('schedule:run');

        $this->assertOutputContains('Executing [TestApp\\Command\\TestAppCommand]');
        $this->assertOutputContains('Test App Command executed');
        $this->assertOutputContains('Executing [TestApp\\Command\\TestAppCommand@anonymous');
        $this->assertErrorContains('Test Exception');

        $this->assertOutputNotContains('Executing [TestPlugin\\Command\\TestPluginCommand]');
        $this->assertOutputNotContains('Test Plugin Command executed');
    }

    public function testRunSingleCallable(): void
    {
        $this->mockService(Scheduler::class, function () {
            $scheduler = new Scheduler(new Container());
            $scheduler->execute(function ($a, $b, $c, ConsoleIo $io) {
                $io->info('Sum');

                return $a + $b + $c;
            }, [1,2,3]);

            return $scheduler;
        });

        $this->exec('schedule:run');

        $this->assertExitSuccess();
        $this->assertOutputContains('Executing [Cake\\Command\\Command@anonymous');
        $this->assertOutputContains('<info>Sum</info>');
    }
}
