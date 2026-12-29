<?php

// symfony/scheduler is optional and not there on Symfony 5.4: without it the
// schedule's class cannot be read at all.
return is_dir(__DIR__ . '/vendor/symfony/scheduler')
    ? []
    : ['parameters' => ['excludePaths' => ['analyse' => [__DIR__ . '/src/Schedule/PerfbaseSchedule.php']]]];
