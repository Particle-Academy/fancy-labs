/**
 * Wait until the image `selector` matches has really loaded, up to `timeout` ms.
 *
 * The host is `php -S`, which answers one request at a time, so on a busy
 * machine the picture can queue behind the page's own polling long after its
 * tag is in the DOM. Waiting for the tag plus a fixed pause fails that run for
 * no fault of the package. An image that never appears, or that the browser
 * could not decode (complete with no width), still returns false.
 */
export async function imageLoaded(page, selector, { timeout = 10_000 } = {}) {
  return page
    .waitForFunction(
      (wanted) => {
        const img = document.querySelector(wanted);
        return !!img && img.complete && img.naturalWidth > 0;
      },
      selector,
      { timeout },
    )
    .then(() => true, () => false);
}
