export function validateParserLimits(limits) {
    const integers = ['rounds', 'calibration_us', 'max_iterations', 'warmup_calls', 'safety_cpu_us', 'timeout_ms'];
    if (!limits || !Array.isArray(limits.sizes) || limits.sizes.length !== 3
        || !limits.sizes.every(value => Number.isSafeInteger(value) && value > 0)
        || limits.sizes[1] !== limits.sizes[0] * 2 || limits.sizes[2] !== limits.sizes[1] * 2
        || integers.some(key => !Number.isSafeInteger(limits[key]) || limits[key] <= 0)
        || !Number.isFinite(limits.growth_max) || limits.growth_max <= 0
        || limits.calibration_us >= limits.safety_cpu_us) throw new Error('Invalid configured parser growth limits.');
    return limits;
}

export function median(values) {
    const ordered = [...values].sort((a, b) => a - b);
    const middle = Math.floor(ordered.length / 2);
    return ordered.length % 2 ? ordered[middle] : (ordered[middle - 1] + ordered[middle]) / 2;
}

export function judgeParser(report, expected) {
    let measured = false;
    const medians = [];
    try {
        validateParserLimits(expected);
        validateParserLimits(report?.limits);
        const keys = ['sizes', 'rounds', 'calibration_us', 'max_iterations', 'warmup_calls', 'safety_cpu_us', 'timeout_ms', 'growth_max'];
        if (keys.some(key => JSON.stringify(report.limits[key]) !== JSON.stringify(expected[key]))
            || report.status !== 'measured' || !Number.isSafeInteger(report.iterations) || report.iterations < 1
            || report.iterations > expected.max_iterations || !Array.isArray(report.series) || report.series.length !== 3) throw new Error('Incomplete parser measurement.');
        if (!Array.isArray(report.calibration) || report.calibration.length === 0) throw new Error('No calibrated batch.');
        let calls = 1;
        for (const [index, sample] of report.calibration.entries()) {
            if (sample?.calls !== calls || ![sample.user_us, sample.system_us].every(value => Number.isSafeInteger(value) && value >= 0)
                || sample.user_us + sample.system_us > expected.safety_cpu_us) throw new Error('Invalid calibration sample.');
            const finished = sample.user_us + sample.system_us >= expected.calibration_us || calls === expected.max_iterations;
            if (index === report.calibration.length - 1) {
                if (!finished || calls !== report.iterations) throw new Error('The batch was not calibrated.');
            } else {
                if (finished) throw new Error('Calibration continued after its stop.');
                calls = Math.min(expected.max_iterations, calls * 2);
            }
        }
        for (const [index, row] of report.series.entries()) {
            if (row?.size !== expected.sizes[index] || !Array.isArray(row.samples) || row.samples.length !== expected.rounds) throw new Error('Missing parser samples.');
            const values = row.samples.map(sample => {
                if (sample?.calls !== report.iterations
                    || ![sample.user_us, sample.system_us].every(value => Number.isSafeInteger(value) && value >= 0)
                    || sample.user_us + sample.system_us <= 0
                    || sample.user_us + sample.system_us > expected.safety_cpu_us) throw new Error('Invalid parser CPU sample.');
                return (sample.user_us + sample.system_us) / sample.calls;
            });
            medians.push(median(values));
        }
        measured = true;
    } catch { /* Incomplete or safety-stopped work is not a growth measurement. */ }
    const proof = report?.no_spawn;
    const noSpawn = proof?.permission_enabled === true && proof.child_allowed === false
        && proof.canary_denied === true && proof.canary_code === 'ERR_ACCESS_DENIED'
        && proof.canary_permission === 'ChildProcess'
        && proof.attempts === 0;
    const ratios = measured ? medians.slice(1).map((value, index) => value / medians[index]) : [];
    return { measured, noSpawn, medians, ratios,
        growth: measured && ratios.every(value => Number.isFinite(value) && value <= expected.growth_max) };
}

/** No wall time enters a verdict. The caller supplies a verified public open(). */
export function measureParser(open, helper, limits, cpu = () => process.cpuUsage()) {
    validateParserLimits(limits);
    const started = cpu();
    const usage = () => { const value = cpu(); return value.user + value.system - started.user - started.system; };
    const call = program => {
        let refused = false;
        try { open({ argv: [program], helper, cols: 90, rows: 30 }); }
        catch (error) {
            if (error?.code === 'ERR_ACCESS_DENIED' || !/helper/i.test(error?.message ?? '')
                || !/missing|not found|does not exist/i.test(error.message)) throw error;
            refused = true;
        }
        if (!refused) throw new Error('The deliberately missing helper did not refuse.');
        if (usage() > limits.safety_cpu_us) throw Object.assign(new Error('Configured parser CPU safety stop; growth not measured.'), { code: 'PARSER_SAFETY_STOP' });
    };
    const sample = (program, iterations) => {
        const before = cpu();
        for (let count = 0; count < iterations; count++) call(program);
        const after = cpu();
        return { user_us: after.user - before.user, system_us: after.system - before.system, calls: iterations };
    };
    const programs = limits.sizes.map(size => 'x.cmd' + '. '.repeat(size) + 'z');
    for (let count = 0; count < limits.warmup_calls; count++) call('ordinary-missing-program');
    let iterations = 1;
    const calibration = [];
    while (true) {
        const result = sample(programs[0], iterations);
        calibration.push(result);
        if (result.user_us + result.system_us >= limits.calibration_us || iterations === limits.max_iterations) break;
        iterations = Math.min(limits.max_iterations, iterations * 2);
    }
    const series = limits.sizes.map(size => ({ size, samples: [] }));
    for (let round = 0; round < limits.rounds; round++) {
        for (let offset = 0; offset < series.length; offset++) {
            const index = (offset + round) % series.length;
            series[index].samples.push(sample(programs[index], iterations));
        }
    }
    return { status: 'measured', limits, iterations, calibration, series };
}
