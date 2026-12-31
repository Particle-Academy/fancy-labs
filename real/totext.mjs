// The published text of a Wikisource page as plain lines, from the page as Wikisource shows it.
const ENT = { amp: '&', lt: '<', gt: '>', quot: '"', nbsp: ' ', emsp: ' ', ensp: ' ', thinsp: ' ', ndash: '–', mdash: '—', hellip: '…', zwnj: '', shy: '' };
export function toText(html) {
  let s = html.replace(/<div class="prp-page-qualityheader[^>]*>.*?<[/]div>/gs, '').replace(/<style.*?<[/]style>/gs, '').replace(/<!--.*?-->/gs, '');
  s = s.replace(/<(sup|span) class="(reference|mw-ref)[^>]*>.*?<[/](sup|span)>/gs, '');
  s = s.replace(/[\n\t]+/g, ' ');
  s = s.replace(/<(br|hr)[^>]*>/g, '\n').replace(/<[/]?(p|div|dl|dt|dd|li|ul|ol|table|tbody|tr|h[1-6]|center|link|poem)( [^>]*)?>/g, '\n');
  s = s.replace(/<span class="wst-gap[^>]*>/g, ' ').replace(/<[/]?(td|th)( [^>]*)?>/g, ' ').replace(/<[^>]*>/g, '');
  s = s.replace(/&#(x?)([0-9a-fA-F]+);/g, (_, x, n) => String.fromCodePoint(parseInt(n, x ? 16 : 10))).replace(/&([a-z]+);/g, (m, n) => ENT[n] ?? m);
  return s.split('\n').map((l) => l.replace(/[\s\u200b\u2060]+/g, ' ').trim()).filter(Boolean).join('\n') + '\n';
}
