#!/usr/bin/env node
/**
 * The Documents lab's NODE lane: the same four operations the PHP lane performs
 * in-process, performed by the Node ports of the writers.
 *
 *   node lanes/node/doc-writer.mjs <kind> schema
 *   node lanes/node/doc-writer.mjs <kind> version
 *   node lanes/node/doc-writer.mjs <kind> validate <document.json>
 *   node lanes/node/doc-writer.mjs <kind> write <document.json> <out-path>
 *   node lanes/node/doc-writer.mjs <kind> read <path>
 *
 * Prints one JSON value on stdout. Exit 1 with a message on stderr when the
 * operation itself could not be carried out — a document that fails validation
 * is an answer, not a crash.
 *
 * The schema handed to the agent is the one THIS package publishes. A Node lane
 * that showed the agent PHP's schema and wrote with Node's writer would measure
 * neither.
 *
 * The contract is shared with lanes/python/doc_writer.py, and
 * App\Lab\Lanes\ProcessDocRuntime drives both.
 */
import { readFileSync } from 'node:fs';
import { installedCommit } from './installed-commit.mjs';

const PACKAGES = {
    workbook: { name: '@particle-academy/holy-sheet' },
    deck: { name: '@particle-academy/dark-slide' },
    document: { name: '@particle-academy/last-word' },
};

const [kind, op, input, out] = process.argv.slice(2);
const pkg = PACKAGES[kind];

if (!pkg) {
    process.stderr.write(`unknown kind: ${kind}\n`);
    process.exit(1);
}

const { Agent: agent } = await import(pkg.name);
const json = (file) => JSON.parse(readFileSync(file, 'utf8'));
const print = (value) => process.stdout.write(JSON.stringify(value));

try {
    switch (op) {
        case 'schema':
            print(kind === 'workbook' ? agent.toolDefinition() : agent.jsonSchema());
            break;

        case 'version':
            print({ name: pkg.name, version: agent.version(), commit: installedCommit(pkg.name), loaded_file: import.meta.resolve(pkg.name) });
            break;

        case 'validate':
            print(agent.validate(json(input)));
            break;

        case 'write': {
            const doc = json(input);
            const errors = agent.validate(doc);

            if (errors.length > 0) {
                print({ written: false, errors });
                break;
            }

            const result = await agent.write(doc, out);
            print({ written: true, bytes: result?.bytes ?? null, errors: [] });
            break;
        }

        case 'read':
            // The workbook port reads a PATH through describe(), the same call
            // the PHP lane makes; the deck and document ports read bytes.
            print(kind === 'workbook' ? await agent.describe(input) : agent.read(readFileSync(input)));
            break;

        default:
            process.stderr.write(`unknown operation: ${op}\n`);
            process.exit(1);
    }
} catch (error) {
    process.stderr.write(`${error instanceof Error ? error.stack ?? error.message : String(error)}\n`);
    process.exit(1);
}
