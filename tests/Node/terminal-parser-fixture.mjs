export const parserLimits = () => ({ sizes: [2048, 4096, 8192], rounds: 5, calibration_us: 50000,
    max_iterations: 32768, warmup_calls: 8, safety_cpu_us: 30000000, timeout_ms: 60000, growth_max: 2.6 });

export const parserReceipt = () => ({ status: 'measured', limits: parserLimits(), iterations: 4,
    calibration: [{ user_us: 10000, system_us: 0, calls: 1 }, { user_us: 20000, system_us: 0, calls: 2 }, { user_us: 50000, system_us: 0, calls: 4 }],
    no_spawn: { permission_enabled: true, child_allowed: false, canary_denied: true, canary_code: 'ERR_ACCESS_DENIED', canary_permission: 'ChildProcess', attempts: 0 },
    series: [2048, 4096, 8192].map((size, index) => ({ size,
        samples: Array.from({ length: 5 }, () => ({ user_us: [40000, 80000, 160000][index], system_us: 0, calls: 4 })) })) });
