import path from 'node:path';
import { PACKAGES } from './consumer-contract.mjs';
import { validateParserLimits } from './parser-growth.mjs';

export function validateJob(job) {
    const refuse = () => { throw new Error('The terminal consumer needs an explicit package selection, owned paths and finite limits.'); };
    if (job?.schema !== 'terminal-job-v1' || !['host', 'pty', 'both'].includes(job?.focus)
        || !/^[a-z0-9-]+$/i.test(job?.tag ?? '')
        || typeof job?.run_dir !== 'string' || !path.isAbsolute(job.run_dir)
        || typeof job?.project_dir !== 'string' || !path.isAbsolute(job.project_dir)
        || path.resolve(job.run_dir).toLowerCase() === path.resolve(job.project_dir).toLowerCase()
        || !job?.selected || typeof job.selected !== 'object' || Array.isArray(job.selected)) refuse();
    const required = job.focus === 'both' ? ['host', 'pty'] : [job.focus];
    if (required.some(role => !Object.hasOwn(job.selected, role))
        || Object.entries(job.selected).some(([role, row]) => !Object.hasOwn(PACKAGES, role)
            || row?.name !== PACKAGES[role] || !/^[0-9a-f]{40}$/.test(row?.commit ?? ''))) refuse();
    for (const key of ['timeout_ms', 'poll_ms', 'max_bytes', 'max_resize_probes',
        'max_command_bytes', 'max_requests', 'max_coverage_files', 'max_coverage_bytes', 'max_functions', 'max_startup_files']) {
        if (!Number.isSafeInteger(job?.limits?.[key]) || job.limits[key] <= 0) refuse();
    }
    if (job.limits.poll_ms >= job.limits.timeout_ms
        || job.limits.max_requests < job.limits.max_resize_probes + 2) refuse();
    validateParserLimits(job.limits.parser);
    return job;
}
