// Observe alongside network-idle, rather than adding a fixed delay afterwards.
export async function pageReadiness(page, { expected = [], hidden = [], options }) {
  const networkStarted = Date.now();
  let networkFinished = false;
  const network = page.waitForLoadState('networkidle', { timeout: options.network_idle_timeout_ms })
    .then(() => ({ limit_reached: false }))
    .catch(error => {
      if (error?.name !== 'TimeoutError') throw error;
      return { limit_reached: true };
    }).then(state => {
      networkFinished = true;
      return { ...state, elapsed_ms: Date.now() - networkStarted, limit_ms: options.network_idle_timeout_ms };
    });
  const islands = (async () => {
    const started = Date.now(), limit = options.island_timeout_ms, sample = options.island_sample_ms;
    let previous = null, readings = 0;
    for (;;) {
      const boxes = await page.evaluate(() => [...document.querySelectorAll('[data-cms-island]')].map(element => {
        const box = element.getBoundingClientRect();
        return { type: element.getAttribute('data-cms-island'), width: box.width, height: box.height };
      }));
      const missing = expected.filter(type => !boxes.some(box => box.type === type));
      const empty = boxes.filter(box => !hidden.includes(box.type) && (box.width <= 0 || box.height <= 0)).map(box => box.type);
      const current = JSON.stringify(boxes);
      const stable = missing.length === 0 && empty.length === 0 && current === previous;
      const elapsed = Date.now() - started;
      readings++;
      if ((stable && networkFinished) || elapsed >= limit) return { limit_reached: !stable, elapsed_ms: elapsed, limit_ms: limit, sample_ms: sample, readings, missing, empty };
      previous = current;
      const pause = new Promise(resolve => setTimeout(resolve, Math.min(sample, limit - elapsed)));
      // Network-idle can wake the final reading; a healthy page pays no extra
      // sampling delay after the wait it already had.
      if (networkFinished) await pause;
      else await Promise.race([pause, network]);
    }
  })();
  const [network_idle, islandState] = await Promise.all([network, islands]);
  return { network_idle, islands: islandState };
}
