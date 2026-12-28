<?php

declare(strict_types=1);

namespace App\Lab;

use ReflectionMethod;
use RuntimeException;

/** Host-owned post-return witnesses. Booting a provider never enables recording. */
final class FmsTrace
{
    public static function returned(string $class, string $method, string $feature, mixed $value): void
    {
        $request = request();
        if ($request->attributes->get('fms_observe') !== true) {
            return;
        }
        $source = new ReflectionMethod($class, $method);
        $file = $source->getFileName();
        $trace = (string) config('lab-fms.trace');
        $bytes = (int) config('lab-fms.trace_bytes');
        $records = (int) config('lab-fms.trace_records');
        if (! is_string($file) || $source->getDeclaringClass()->getName() !== $class || $trace === '' || $bytes < 1 || $records < 1) {
            throw new RuntimeException('FMS parent source or recording bounds are invalid.');
        }
        $stream = fopen($trace, 'c+');
        if ($stream === false || ! flock($stream, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the FMS execution receipt.');
        }
        try {
            $size = fstat($stream)['size'];
            if ($size > $bytes) {
                throw new RuntimeException('FMS execution receipt exceeded its byte bound.');
            }
            $count = 0;
            while (fgets($stream) !== false) {
                $count++;
            }
            $event = ['schema' => 'flabs.fms-parent-return.v1', 'index' => $count + 1,
                'nonce_sha256' => hash('sha256', (string) config('lab-fms.nonce')), 'class' => $class, 'method' => $method,
                'file' => realpath($file), 'sha256' => hash_file('sha256', $file),
                'subject' => $request->attributes->get('fms_subject'), 'action' => $request->header('X-Lab-Fms-Action'),
                'feature' => $feature, 'value' => $value];
            $line = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            if ($count >= $records || $size + strlen($line) > $bytes || fwrite($stream, $line) !== strlen($line)) {
                throw new RuntimeException('FMS execution receipt cannot be written within its configured bounds.');
            }
            fflush($stream);
        } finally {
            flock($stream, LOCK_UN);
            fclose($stream);
        }
    }
}
