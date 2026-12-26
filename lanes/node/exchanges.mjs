/**
 * Record what a page's requests were answered with, for a driver to check.
 *
 * The page can act on a reply before this side has finished reading its body,
 * so `exchanges` may still lack the newest one when the page already shows its
 * effect. Await `settled()` before reading it: every reply that has arrived is
 * then recorded.
 *
 * @param page      a Playwright page
 * @param describe  async (response) => the row to record, or null to skip it
 */
export function recordExchanges(page, describe) {
  const exchanges = [];
  const reading = [];
  page.on('response', (response) => {
    reading.push((async () => {
      const row = await describe(response);
      if (row) exchanges.push(row);
    })());
  });
  return { exchanges, settled: async () => { await Promise.all(reading); } };
}
