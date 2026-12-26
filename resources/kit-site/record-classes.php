<?php

/*
 * Prepended (auto_prepend_file) to every request the kit site host serves
 * during a lab run. READ-ONLY: it registers no autoloader and changes nothing
 * about how a class loads. At the end of each request it appends the
 * first-party classes that request had declared to the run's class log.
 *
 *   LAB_CLASS_LOG       the log file (one class name per line)
 *   LAB_CLASS_PREFIXES  comma-separated namespace prefixes worth recording
 *                       (the first-party packages' PSR-4 roots, from composer.lock)
 *
 * Which package a class belongs to, and whether a package that only BOOTED
 * (its service provider) counts, is decided by the lab afterwards, not here.
 */

(static function (): void {
    $log = getenv('LAB_CLASS_LOG');
    $prefixes = array_values(array_filter(explode(',', (string) getenv('LAB_CLASS_PREFIXES'))));
    if (! is_string($log) || $log === '' || $prefixes === []) {
        return;
    }

    register_shutdown_function(static function () use ($log, $prefixes): void {
        $hits = [];
        // Enums are classes here: get_declared_classes() lists them too.
        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $name) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    $hits[] = $name;
                    break;
                }
            }
        }
        if ($hits !== []) {
            file_put_contents($log, implode("\n", $hits)."\n", FILE_APPEND | LOCK_EX);
        }
    });
})();
