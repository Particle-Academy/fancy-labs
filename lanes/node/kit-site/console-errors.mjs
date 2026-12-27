// Which browser console errors count against the page.
//
// The driver ends the relay session itself, with the page still open. The page
// is then told 410 on its next receive, which is the relay's correct answer, and
// the browser logs it as an error. That answer, from that session, after the
// driver ended it, is the only one set aside. A page that keeps asking after it
// was told is a defect and is reported.

/** An address without its query, where a token could be. */
export const withoutQuery = (url) => String(url ?? '').split(/[?#]/)[0];

/**
 * @param {{ errors: string[] }} log where the errors that count go
 * @param {string} sessionUrl the relay session's base address
 * @param {number} allowance how many 410 answers an ended page may meet
 */
export function consoleErrors(log, sessionUrl, allowance = 2) {
  let ended = false;
  let answered = 0;

  return {
    end() { ended = true; },
    record(text, url) {
      const at = withoutQuery(url);
      const gone = ended && at.startsWith(`${sessionUrl}/`) && /status of 410\b/.test(text);
      if (gone && ++answered <= allowance) return;
      log.errors.push((at ? `${text} [${at}]` : text).slice(0, 600));
    },
  };
}
