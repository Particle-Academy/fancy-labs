// The Node Inbox host: the half a consumer writes on top of
// @particle-academy/fancy-connector-core, following its AGENTS.md. The PHP
// twin is host/php/Inbox.php; the two must make the same decisions.
//
// Inbound mail arrives the way a provider's inbound webhook delivers it: the
// VERIFIED envelope sender (name and address) the provider reports, the outer
// subject and date, and the message itself (raw MIME, or the text and html
// parts). The Inbox records who the message is FROM:
//
// - When the envelope sender is one of the host's OWN users (one of their
//   aliases, by exact address) and parseForward finds a forward, the ORIGINAL
//   sender is recorded: name, address, date and subject.
// - When the parse is `none`, the envelope sender, subject and date are
//   recorded as they arrived. Nothing is inferred: a missing name stays null.
// - When the sender is NOT a known user, a forward block is text anyone can
//   type, so it is not believed: the envelope sender is kept.
//
// Every record is stored in the host's own SQLite file and read back.
import { DatabaseSync } from 'node:sqlite';
import { parseForward } from '@particle-academy/fancy-connector-core';

export class Inbox {
  /** @param {string} database @param {string[]} knownAddresses the users' verified aliases */
  constructor(database, knownAddresses) {
    this.users = new Set(knownAddresses.map((a) => a.trim().toLowerCase()));
    this.db = new DatabaseSync(database);
    this.db.exec(`CREATE TABLE IF NOT EXISTS messages (id INTEGER PRIMARY KEY, message_key TEXT NOT NULL, sender_name TEXT, sender_address TEXT,
      date_raw TEXT, date_local TEXT, date_iso TEXT, subject TEXT, attributed INTEGER NOT NULL, via TEXT NOT NULL, forward TEXT NOT NULL)`);
  }

  isKnownUser(address) {
    return typeof address === 'string' && this.users.has(address.trim().toLowerCase());
  }

  receive(inbound) {
    const forward = inbound.raw !== undefined && inbound.raw !== null
      ? parseForward({ raw: inbound.raw })
      : parseForward({ text: inbound.text ?? null, html: inbound.html ?? null });
    const outer = inbound.from;
    let row;
    if (forward.format !== 'none' && this.isKnownUser(outer.address ?? null)) {
      row = [forward.from?.name ?? null, forward.from?.address ?? null, forward.date?.raw ?? null, forward.date?.local ?? null,
        forward.date?.iso ?? null, forward.subject, 1, forward.format];
    } else {
      row = [outer.name ?? null, outer.address ?? null, inbound.date ?? null, null, null, inbound.subject ?? null, 0,
        forward.format === 'none' ? 'direct' : 'untrusted-forward'];
    }
    const info = this.db.prepare(`INSERT INTO messages (message_key, sender_name, sender_address, date_raw, date_local, date_iso, subject, attributed, via, forward)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`).run(inbound.key, ...row, JSON.stringify(forward));
    return { record: this.read(Number(info.lastInsertRowid)), forward };
  }

  read(id) {
    const r = this.db.prepare('SELECT * FROM messages WHERE id = ?').get(id);
    return {
      sender: { name: r.sender_name, address: r.sender_address },
      date: r.date_raw === null ? null : { raw: r.date_raw, local: r.date_local, iso: r.date_iso },
      subject: r.subject,
      attributed: r.attributed === 1,
      via: r.via,
    };
  }

  close() {
    this.db.close();
  }
}
