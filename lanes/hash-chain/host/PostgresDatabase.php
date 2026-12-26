<?php

declare(strict_types=1);

namespace LabHashChain;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/** Owns one generated database. No default Laravel connection or other session is touched. */
final class PostgresDatabase
{
    private ?PDO $admin = null;

    private ?string $database = null;

    private array $transport = [];

    private ?array $cluster = null;

    private bool $created = false;

    private bool $closed = false;

    private array $info = ['status' => 'unavailable', 'reason' => 'PostgreSQL was not initialized.'];

    private function __construct(private string $root, private array $limits) {}

    public static function open(string $root, array $limits, string $bin, array $admin): self
    {
        $self = new self($root, $limits);
        if (! in_array('pgsql', PDO::getAvailableDrivers(), true)) {
            $self->info['reason'] = 'PDO PostgreSQL driver is unavailable; PostgreSQL was not covered.';

            return $self;
        }
        $suffix = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        $private = $bin !== '' && is_file($bin.'/initdb'.$suffix) && is_file($bin.'/pg_ctl'.$suffix);
        try {
            $self->transport = $private ? $self->startCluster($bin, $suffix) : $admin;
            if (empty($self->transport['host']) || empty($self->transport['username']) || empty($self->transport['port'])) {
                $self->info['reason'] = 'Private server binaries and an explicit PostgreSQL maintenance transport are unavailable; not covered.';

                return $self;
            }
            foreach (['host', 'username'] as $key) {
                if (! is_string($self->transport[$key]) || preg_match('/[;\x00\r\n]/', $self->transport[$key])) {
                    throw new RuntimeException('Invalid PostgreSQL maintenance transport.');
                }
            }
            $port = filter_var($self->transport['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if ($port === false) {
                throw new RuntimeException('Invalid PostgreSQL maintenance port.');
            }
            // Maintenance database only. Never inherit an application database name.
            $dsn = 'pgsql:host='.$self->transport['host'].';port='.$port.';dbname=postgres;connect_timeout='.(int) $limits['connect_timeout'];
            $self->admin = new PDO($dsn, $self->transport['username'], $self->transport['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $self->admin->exec('SET statement_timeout = '.(int) $limits['database_timeout_ms']);
            if ($self->cluster !== null && realpath($self->admin->query('show data_directory')->fetchColumn()) !== realpath($self->cluster['data'])) {
                throw new RuntimeException('Private PostgreSQL identity does not match its new data directory.');
            }
            $self->database = 'flabs_hash_chain_'.bin2hex(random_bytes(8));
            Connection::assertName($self->database, $self->database);
            // One attempt only. A CREATE failure never authorizes a DROP or retry.
            $self->admin->exec('CREATE DATABASE "'.$self->database.'"');
            $self->created = true;
            $self->transport['database'] = $self->database;
            $probe = Connection::open(['backend' => 'pgsql', 'database' => $self->database, 'limits' => $limits], $self->transport);
            $probe = null;
            $self->info = ['status' => 'available', 'mode' => $private ? 'private_cluster' : 'owned_database_on_existing_server',
                'database' => $self->database, 'identity_guarded' => true];
        } catch (Throwable $error) {
            // Never print PDO DSNs, user names or passwords from exception text.
            $reason = $error instanceof PDOException ? 'PostgreSQL create/identity operation refused (SQLSTATE '.$error->getCode().').' : $error->getMessage();
            $self->info = ['status' => 'unavailable', 'reason' => $reason.' PostgreSQL was not covered.'];
        }

        return $self;
    }

    public function info(): array
    {
        return $this->info;
    }

    /** Passed in memory/stdin only; never put this in a job/report/log file. */
    public function transport(): array
    {
        return $this->info['status'] === 'available' ? $this->transport : [];
    }

    public function close(): array
    {
        if ($this->closed) {
            return $this->info;
        }
        $this->closed = true;
        $cleanup = ['database' => $this->created ? $this->database : null, 'created' => $this->created,
            'dropped' => $this->created ? false : null, 'terminated_other_sessions' => false];
        try {
            if ($this->created && $this->admin !== null && $this->database !== null) {
                Connection::assertName($this->database, $this->database);
                $this->admin->exec('DROP DATABASE "'.$this->database.'"');
                $readBack = $this->admin->prepare('SELECT count(*) FROM pg_database WHERE datname = ?');
                $readBack->execute([$this->database]);
                $cleanup['absent_after_drop'] = (int) $readBack->fetchColumn() === 0;
                $cleanup['dropped'] = $cleanup['absent_after_drop'];
            }
        } catch (Throwable $error) {
            $cleanup['reason'] = 'Cleanup of the exact owned database could not be verified (SQLSTATE '.$error->getCode().'); no retry or session termination was attempted.';
        } finally {
            $this->admin = null;
            if ($this->cluster !== null) {
                $pid = $this->cluster['pid'];
                try {
                    $stop = Command::run([$this->cluster['ctl'], 'kill', 'INT', (string) $pid], $this->root.'/postgres-stop', $this->root, $this->limits);
                    $end = microtime(true) + $this->limits['postgres_stop_timeout'];
                    while (is_file($this->cluster['data'].'/postmaster.pid') && microtime(true) < $end) {
                        usleep($this->limits['poll_ms'] * 1000);
                        clearstatcache(true, $this->cluster['data'].'/postmaster.pid');
                    }
                    if (is_file($this->cluster['data'].'/postmaster.pid')) {
                        Command::run([$this->cluster['ctl'], 'kill', 'KILL', (string) $pid], $this->root.'/postgres-stop-forced', $this->root, $this->limits);
                        $cleanup['private_cluster_stopped'] = false;
                    } else {
                        $cleanup['private_cluster_stopped'] = $stop['exit'] === 0;
                    }
                } catch (Throwable) {
                    $cleanup['private_cluster_stopped'] = false;
                }
            }
        }
        $this->info['cleanup'] = $cleanup;

        return $this->info;
    }

    private function startCluster(string $bin, string $suffix): array
    {
        $data = $this->root.'/postgres-data';
        if (file_exists($data)) {
            throw new RuntimeException('Existing private PostgreSQL data is preserved.');
        }
        $init = Command::run([$bin.'/initdb'.$suffix, '-D', $data, '-U', 'lab_hash_chain', '--auth=trust', '--no-locale', '--encoding=UTF8'], $this->root.'/postgres-init', $this->root, $this->limits);
        if ($init['exit'] !== 0) {
            throw new RuntimeException('Private PostgreSQL initialization failed; no shared fallback was attempted.');
        }
        $error = 0;
        $message = '';
        $socket = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
        if ($socket === false) {
            throw new RuntimeException('Cannot reserve a loopback port for private PostgreSQL.');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($address, strrpos($address, ':') + 1);
        $ctl = $bin.'/pg_ctl'.$suffix;
        $start = Command::run([$ctl, 'start', '-D', $data, '-l', $this->root.'/postgres-server.log', '-w', '-t', (string) $this->limits['postgres_start_timeout'], '-o', '-h 127.0.0.1 -p '.$port], $this->root.'/postgres-start', $this->root, $this->limits);
        $pidFile = $data.'/postmaster.pid';
        if (! is_file($pidFile)) {
            throw new RuntimeException('Private PostgreSQL did not record a process; no shared fallback was attempted.');
        }
        $pid = (int) strtok(file_get_contents($pidFile), "\n");
        if ($pid < 1) {
            throw new RuntimeException('Private PostgreSQL did not record its own process id.');
        }
        $this->cluster = ['data' => $data, 'pid' => $pid, 'ctl' => $ctl];
        if ($start['exit'] !== 0) {
            throw new RuntimeException('Private PostgreSQL startup failed; its recorded process will be stopped.');
        }

        return ['host' => '127.0.0.1', 'port' => $port, 'username' => 'lab_hash_chain', 'password' => ''];
    }
}
