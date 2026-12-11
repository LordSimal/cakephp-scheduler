<?php
/**
 * @var \CakeScheduler\CakeSchedulerPlugin $this
 * @var \Cake\Http\BaseApplication $app
 */

use Cake\Core\PluginApplicationInterface;
use CakeScheduler\CakeSchedulerInterface;
use CakeScheduler\Scheduler\Scheduler;

$container = $app->getContainer();
// This needs to be a singleton. Pass the app container directly so both the League based
// `Cake\Core\Container` and the `Cake\Core\CakeContainerBridge` (`App.container = cake`) work.
$scheduler = new Scheduler($container);
$container->addShared(Scheduler::class, $scheduler);

if ($app instanceof CakeSchedulerInterface) {
    $app->schedule($scheduler);
}

if ($app instanceof PluginApplicationInterface) {
    foreach ($app->getPlugins() as $plugin) {
        if ($plugin instanceof CakeSchedulerInterface) {
            $plugin->schedule($scheduler);
        }
    }
}
