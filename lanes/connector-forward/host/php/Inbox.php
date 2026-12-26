<?php

declare(strict_types=1);

namespace LabInbox;

use ParticleAcademy\Connectors\Forward;
use PDO;

/**
 * The PHP Inbox host: the half a consumer writes on top of
 * fancy-connector-core, following its AGENTS.md. The TypeScript twin is
 * host/js/inbox.mjs; the two must make the same decisions.
 *
 * Inbound mail arrives the way a provider's inbound webhook delivers it: the
 * VERIFIED envelope sender (name and address) the provider reports, the
 * outer subject and date, and the message itself (raw MIME, or the text and
 * html parts). The Inbox records who the message is FROM:
 *
 * - When the envelope sender is one of the host's OWN users (one of their
 *   aliases, by exact address) and Forward::parse finds a forward, the
 *   ORIGINAL sender is recorded: name, address, date and subject.
 * - When the parse is `none`, the envelope sender, subject and date are
 *   recorded as they arrived. Nothing is inferred: a missing name stays null.
 * - When the sender is NOT a known user, a forward block is text anyone can
 *   type, so it is not believed: the envelope sender is kept.
 *
 * Every record is stored in the host's own SQLite file and read back.
 */
final class Inbox
{
    private PDO $db;

    /** @var array<string, true> */
    private array $users = [];

    /** @param list<string> $knownAddresses the users' verified aliases */
    public function __construct(string $database, array $knownAddresses)
    {
        foreach ($knownAddresses as $address) {
            $this->users[strtolower(trim($address))] = true;
        }
        $this->db = new PDO('sqlite:'.$database);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE IF NOT EXISTS messages (id INTEGER PRIMARY KEY, message_key TEXT NOT NULL, sender_name TEXT, sender_address TEXT,
            date_raw TEXT, date_local TEXT, date_iso TEXT, subject TEXT, attributed INTEGER NOT NULL, via TEXT NOT NULL, forward TEXT NOT NULL)');
    }

    /** Whether an envelope address is one of the host's own users. */
    public function isKnownUser(?string $address): bool
    {
        return $address !== null && isset($this->users[strtolower(trim($address))]);
    }

    /**
     * @param  array{key:string, from:array{name:?string, address:?string}, subject:?string, date:?string, raw?:?string, text?:?string, html?:?string}  $inbound
     * @return array{record:array<string,mixed>, forward:array<string,mixed>}
     */
    public function receive(array $inbound): array
    {
        $forward = isset($inbound['raw'])
            ? Forward::parse(raw: $inbound['raw'])
            : Forward::parse(text: $inbound['text'] ?? null, html: $inbound['html'] ?? null);
        $parsed = $forward->toArray();
        $outer = $inbound['from'];

        if ($forward->format !== 'none' && $this->isKnownUser($outer['address'] ?? null)) {
            $row = [$parsed['from']['name'] ?? null, $parsed['from']['address'] ?? null, $parsed['date']['raw'] ?? null, $parsed['date']['local'] ?? null,
                $parsed['date']['iso'] ?? null, $parsed['subject'], 1, $forward->format];
        } else {
            $row = [$outer['name'] ?? null, $outer['address'] ?? null, $inbound['date'] ?? null, null, null, $inbound['subject'] ?? null, 0,
                $forward->format === 'none' ? 'direct' : 'untrusted-forward'];
        }

        $insert = $this->db->prepare('INSERT INTO messages (message_key, sender_name, sender_address, date_raw, date_local, date_iso, subject, attributed, via, forward)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $insert->execute([$inbound['key'], ...$row, json_encode($parsed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);

        return ['record' => $this->read((int) $this->db->lastInsertId()), 'forward' => $parsed];
    }

    /** @return array<string,mixed> the stored record, as the host reads it back */
    public function read(int $id): array
    {
        $select = $this->db->prepare('SELECT * FROM messages WHERE id = ?');
        $select->execute([$id]);
        $r = $select->fetch(PDO::FETCH_ASSOC);

        return [
            'sender' => ['name' => $r['sender_name'], 'address' => $r['sender_address']],
            'date' => $r['date_raw'] === null ? null : ['raw' => $r['date_raw'], 'local' => $r['date_local'], 'iso' => $r['date_iso']],
            'subject' => $r['subject'],
            'attributed' => (int) $r['attributed'] === 1,
            'via' => $r['via'],
        ];
    }
}
