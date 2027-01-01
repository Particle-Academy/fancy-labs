//! From a grey page to straight, evenly lit, 32-pixel-high line images in reading order.
use crate::raster::Img;

pub const LINE_H: usize = 32;
const INK_H: f32 = 26.0;
const STRETCH: f32 = 1.2;

pub struct Seg {
    pub x0: usize,
    pub x1: usize,
    /// LINE_H rows by `cw` columns, 0 = paper, 1 = ink.
    pub crop: Vec<f32>,
    pub cw: usize,
}
pub struct Row {
    pub top: usize,
    pub bottom: usize,
    pub segs: Vec<Seg>,
}
#[derive(Clone, Copy, Debug)]
pub struct Comp { pub x0: usize, pub y0: usize, pub x1: usize, pub y1: usize, pub area: usize }
impl Comp {
    fn h(&self) -> f32 { (self.y1 - self.y0) as f32 }
}

/// Divides out the paper: the result is ink strength, 0 on paper.
pub fn flatten(img: &Img) -> Img {
    let (w, h) = (img.w, img.h);
    let cell = (w.max(h) / 90).clamp(12, 48);
    let (gw, gh) = (w.div_ceil(cell), h.div_ceil(cell));
    let mut g = vec![0f32; gw * gh];
    for gy in 0..gh { for gx in 0..gw {
        let mut hist = [0u32; 128];
        let mut n = 0;
        // Look a little beyond the cell so that dense text still has paper in view.
        let (y0, y1) = ((gy * cell).saturating_sub(cell / 2), (gy * cell + cell + cell / 2).min(h));
        let (x0, x1) = ((gx * cell).saturating_sub(cell / 2), (gx * cell + cell + cell / 2).min(w));
        for y in (y0..y1).step_by(2) { for x in (x0..x1).step_by(2) {
            hist[(img.px[y * w + x] * 127.0) as usize & 127] += 1;
            n += 1;
        } }
        let mut left = n / 5;
        let mut b = 127;
        while b > 0 && hist[b] <= left { left -= hist[b]; b -= 1; }
        g[gy * gw + gx] = (b as f32 + 0.5) / 127.0;
    } }
    // 3x3 median takes out cells that saw only ink.
    let mut s = g.clone();
    for y in 0..gh { for x in 0..gw {
        let mut v = [0f32; 9];
        let mut n = 0;
        for yy in y.saturating_sub(1)..(y + 2).min(gh) { for xx in x.saturating_sub(1)..(x + 2).min(gw) { v[n] = g[yy * gw + xx]; n += 1; } }
        v[..n].sort_by(|a, b| a.total_cmp(b));
        s[y * gw + x] = v[n * 2 / 3].max(0.05);
    } }
    let mut out = Img::new(w, h, 0.0);
    let c = cell as f32;
    let xs: Vec<(usize, usize, f32)> = (0..w).map(|x| {
        let f = ((x as f32 + 0.5) / c - 0.5).clamp(0.0, (gw - 1) as f32);
        (f as usize, (f as usize + 1).min(gw - 1), f.fract())
    }).collect();
    for y in 0..h {
        let f = ((y as f32 + 0.5) / c - 0.5).clamp(0.0, (gh - 1) as f32);
        let (a, b, t) = (f as usize * gw, (f as usize + 1).min(gh - 1) * gw, f.fract());
        for x in 0..w {
            let (i, j, u) = xs[x];
            let bg = (s[a + i] * (1.0 - u) + s[a + j] * u) * (1.0 - t) + (s[b + i] * (1.0 - u) + s[b + j] * u) * t;
            out.px[y * w + x] = ((bg - img.px[y * w + x]) / bg).clamp(0.0, 1.0);
        }
    }
    out
}

/// Slight 1-2-1 smoothing, then Otsu's threshold.
fn binarise(ink: &Img) -> Vec<bool> {
    let (w, h) = (ink.w, ink.h);
    let mut t = vec![0f32; w * h];
    let mut hist = [0f64; 256];
    for y in 0..h {
        let (a, b, c) = (y.saturating_sub(1) * w, y * w, (y + 1).min(h - 1) * w);
        for x in 0..w {
            let (l, r) = (x.saturating_sub(1), (x + 1).min(w - 1));
            let p = &ink.px;
            let v = (4.0 * p[b + x] + 2.0 * (p[b + l] + p[b + r] + p[a + x] + p[c + x]) + p[a + l] + p[a + r] + p[c + l] + p[c + r]) / 16.0;
            t[b + x] = v;
            hist[(v * 255.0) as usize] += 1.0;
        }
    }
    let total: f64 = hist.iter().sum();
    let sum: f64 = hist.iter().enumerate().map(|(i, v)| i as f64 * v).sum();
    let (mut wb, mut sb, mut best, mut th) = (0.0, 0.0, -1.0, 128);
    for i in 0..256 {
        wb += hist[i];
        if wb == 0.0 { continue; }
        let wf = total - wb;
        if wf <= 0.0 { break; }
        sb += i as f64 * hist[i];
        let d = sb / wb - (sum - sb) / wf;
        let v = wb * wf * d * d;
        if v > best { best = v; th = i; }
    }
    let th = ((th as f32 + 1.0) / 255.0).max(0.08);
    t.into_iter().map(|v| v > th).collect()
}

/// Skew in degrees (positive = the text runs down to the right), found from the sharpness of the row profile.
pub fn skew(bin: &[bool], w: usize, h: usize) -> f32 {
    let mut pts: Vec<(f32, f32)> = vec![];
    // Bottom edges of ink carry the baselines.
    for y in 0..h - 1 { for x in 0..w {
        if bin[y * w + x] && !bin[(y + 1) * w + x] { pts.push((x as f32, y as f32)); }
    } }
    if pts.len() < 20 { return 0.0; }
    let step = (pts.len() / 60_000).max(1);
    let pts: Vec<_> = pts.into_iter().step_by(step).collect();
    let score = |deg: f32| -> f64 {
        let t = deg.to_radians().tan();
        let off = w as f32 * t.abs() + 2.0;
        let mut hist = vec![0f32; (h as f32 + 2.0 * off) as usize + 4];
        for &(x, y) in &pts {
            let v = y - x * t + off;
            let i = v as usize;
            let f = v - i as f32;
            hist[i] += 1.0 - f;
            hist[i + 1] += f;
        }
        hist.iter().map(|&v| (v as f64) * (v as f64)).sum()
    };
    let (mut best, mut step) = (0.0f32, 0.25f32);
    let mut bs = score(0.0);
    for i in -24i32..=24 {
        let d = i as f32 * step;
        let s = score(d);
        if s > bs { bs = s; best = d; }
    }
    while step > 0.02 {
        step *= 0.5;
        for d in [best - step, best + step] {
            let s = score(d);
            if s > bs { bs = s; best = d; }
        }
    }
    best
}

fn rotate(img: &Img, deg: f32) -> Img {
    let (w, h) = (img.w, img.h);
    let (s, c) = deg.to_radians().sin_cos();
    let (cx, cy) = (w as f32 / 2.0, h as f32 / 2.0);
    let mut o = Img::new(w, h, 0.0);
    for y in 0..h {
        let dy = y as f32 - cy;
        for x in 0..w {
            let dx = x as f32 - cx;
            let (sx, sy) = (cx + dx * c - dy * s, cy + dx * s + dy * c);
            if sx < 0.0 || sy < 0.0 { continue; }
            let (ix, iy) = (sx as usize, sy as usize);
            if ix + 1 >= w || iy + 1 >= h { continue; }
            let (fx, fy) = (sx - ix as f32, sy - iy as f32);
            let p = iy * w + ix;
            let q = &img.px;
            o.px[y * w + x] = (q[p] * (1.0 - fx) + q[p + 1] * fx) * (1.0 - fy) + (q[p + w] * (1.0 - fx) + q[p + w + 1] * fx) * fy;
        }
    }
    o
}

/// 8-connected components, by runs.
pub fn components(bin: &[bool], w: usize, h: usize) -> Vec<Comp> {
    let mut runs: Vec<(usize, usize, usize)> = vec![];
    let mut parent: Vec<usize> = vec![];
    fn find(p: &mut [usize], mut i: usize) -> usize {
        while p[i] != i { p[i] = p[p[i]]; i = p[i]; }
        i
    }
    let mut prev = 0..0;
    for y in 0..h {
        let start = runs.len();
        let row = &bin[y * w..(y + 1) * w];
        let mut x = 0;
        while x < w {
            if !row[x] { x += 1; continue; }
            let a = x;
            while x < w && row[x] { x += 1; }
            runs.push((a, x, y));
            parent.push(parent.len());
        }
        let mut j = prev.start;
        for i in start..runs.len() {
            while j < prev.end && runs[j].1 < runs[i].0 { j += 1; }
            let mut k = j;
            while k < prev.end && runs[k].0 <= runs[i].1 {
                let (a, b) = (find(&mut parent, i), find(&mut parent, k));
                parent[a.max(b)] = a.min(b);
                k += 1;
            }
        }
        prev = start..runs.len();
    }
    let mut idx = vec![usize::MAX; runs.len()];
    let mut out: Vec<Comp> = vec![];
    for i in 0..runs.len() {
        let r = find(&mut parent, i);
        let (a, b, y) = runs[i];
        if idx[r] == usize::MAX {
            idx[r] = out.len();
            out.push(Comp { x0: a, y0: y, x1: b, y1: y + 1, area: 0 });
        }
        let c = &mut out[idx[r]];
        c.x0 = c.x0.min(a);
        c.x1 = c.x1.max(b);
        c.y1 = c.y1.max(y + 1);
        c.area += b - a;
    }
    out
}

fn overlap(a: (f32, f32), b: (f32, f32)) -> f32 {
    (a.1.min(b.1) - a.0.max(b.0)) / (a.1 - a.0).min(b.1 - b.0).max(1.0)
}
fn median(mut v: Vec<f32>) -> f32 {
    v.sort_by(|a, b| a.total_cmp(b));
    v[v.len() / 2]
}

/// Typical height, weighted by area so that specks do not count.
fn typical(comps: &[Comp], w: usize, h: usize) -> Option<f32> {
    let mut hs: Vec<(usize, usize)> = comps.iter().filter(|c| c.y1 - c.y0 < h / 4 + 8 && c.x1 - c.x0 < w).map(|c| (c.y1 - c.y0, c.area)).collect();
    hs.sort();
    let total: usize = hs.iter().map(|v| v.1).sum();
    let mut acc = 0;
    hs.iter().find(|v| { acc += v.1; acc * 2 >= total }).map(|v| v.0 as f32)
}

/// Takes out underlines and ruled lines: thin, much wider than a letter. Returns whether there were any.
fn unrule(ink: &mut Img, bin: &mut [bool], typ: f32) -> bool {
    let (w, h) = (ink.w, ink.h);
    let long = (2.2 * typ).max(24.0) as usize;
    let thick = (0.24 * typ).max(3.0) as usize;
    let mut hit = vec![false; w * h];
    for y in 0..h {
        let mut x = 0;
        while x < w {
            if !bin[y * w + x] { x += 1; continue; }
            let a = x;
            while x < w && bin[y * w + x] { x += 1; }
            if x - a >= long { hit[y * w + a..y * w + x].fill(true); }
        }
    }
    let mut any = false;
    for x in 0..w {
        let mut y = 0;
        while y < h {
            if !hit[y * w + x] { y += 1; continue; }
            let a = y;
            while y < h && hit[y * w + x] { y += 1; }
            if y - a > thick { continue; }
            any = true;
            // Letters that cross the line keep their stroke.
            let (up, down) = (a >= 2 && bin[(a - 2) * w + x], y + 1 < h && bin[(y + 1) * w + x]);
            if up && down { continue; }
            // Take the soft edge too, on the sides where nothing touches.
            let (b, e) = (if up { a } else { a.saturating_sub(1) }, if down { y } else { (y + 1).min(h) });
            for q in b..e { bin[q * w + x] = false; ink.px[q * w + x] = 0.0; }
        }
    }
    any
}

/// Punch holes and round seals: their blobs, and the bits inside them.
fn without_seals(comps: Vec<Comp>, typ: f32) -> Vec<Comp> {
    let big: Vec<Comp> = comps.iter().copied().filter(|c| {
        let (cw, ch) = ((c.x1 - c.x0) as f32, c.h());
        let round = cw / ch > 0.6 && cw / ch < 1.7;
        round && ch < 9.0 * typ && ((ch > 1.5 * typ && c.area as f32 > 0.6 * cw * ch) || ch > 3.4 * typ)
    }).collect();
    comps.into_iter().filter(|c| !big.iter().any(|b| c.x0 >= b.x0 && c.x1 <= b.x1 && c.y0 >= b.y0 && c.y1 <= b.y1)).collect()
}

/// Rows as (top, bottom, [(x0, x1)]) in reading order.
pub fn find_rows(comps: &[Comp], w: usize, h: usize) -> Vec<(usize, usize, Vec<(usize, usize)>)> {
    let Some(typ) = typical(comps, w, h) else { return vec![] };
    let mut big: Vec<Comp> = comps.iter().copied().filter(|c| c.h() >= (0.4 * typ).max(4.0) && c.h() <= 5.0 * typ && c.area >= 6).collect();
    big.sort_by_key(|c| c.x0);
    // Link every letter to all close ones on its right in the same line (a comma alone would not carry the line on).
    let n = big.len();
    let mut parent: Vec<usize> = (0..n).collect();
    fn find(p: &mut [usize], mut i: usize) -> usize {
        while p[i] != i { p[i] = p[p[i]]; i = p[i]; }
        i
    }
    for i in 0..n {
        let a = big[i];
        for j in i + 1..n {
            let b = big[j];
            let gap = b.x0 as f32 - a.x1 as f32;
            if gap > 2.2 * a.h().max(typ) { if gap > 6.0 * typ { break; } continue; }
            if overlap((a.y0 as f32, a.y1 as f32), (b.y0 as f32, b.y1 as f32)) < 0.45 || a.h().max(b.h()) > 3.2 * a.h().min(b.h()) { continue; }
            let (x, y) = (find(&mut parent, i), find(&mut parent, j));
            parent[x] = y;
        }
    }
    struct Chain { core: (f32, f32), x: (usize, usize), y: (usize, usize) }
    let mut groups: std::collections::BTreeMap<usize, Vec<Comp>> = Default::default();
    for i in 0..n { let r = find(&mut parent, i); groups.entry(r).or_default().push(big[i]); }
    let mut chains: Vec<Chain> = groups.into_values().map(|g| {
        let core = (median(g.iter().map(|c| c.y0 as f32).collect()), median(g.iter().map(|c| c.y1 as f32).collect()));
        let ch = (core.1 - core.0).max(4.0);
        let ok = |c: &&Comp| c.y0 as f32 > core.0 - 0.8 * ch && (c.y1 as f32) < core.1 + 0.6 * ch;
        Chain {
            core,
            x: (g.iter().map(|c| c.x0).min().unwrap(), g.iter().map(|c| c.x1).max().unwrap()),
            y: (g.iter().filter(ok).map(|c| c.y0).min().unwrap_or(core.0 as usize), g.iter().filter(ok).map(|c| c.y1).max().unwrap_or(core.1 as usize)),
        }
    }).collect();
    chains.sort_by_key(|c| std::cmp::Reverse(c.x.1 - c.x.0));
    struct R { core: (f32, f32), y: (usize, usize), segs: Vec<(usize, usize)> }
    let mut rows: Vec<R> = vec![];
    for c in chains {
        // An apostrophe, comma or accent: much lower than a line that it lies in.
        let ch = (c.y.1 - c.y.0) as f32;
        let mark = rows.iter_mut().find(|r| {
            let h = (r.y.1 - r.y.0) as f32;
            let (a, b) = (r.y.0 as f32 - 0.15 * h, r.y.1 as f32 + 0.2 * h);
            ch < 0.55 * h && (c.y.1 as f32).min(b) - (c.y.0 as f32).max(a) > 0.7 * ch && r.segs.iter().any(|s| c.x.1 as f32 > s.0 as f32 - 1.2 * h && (c.x.0 as f32) < s.1 as f32 + 1.2 * h)
        });
        if let Some(r) = mark {
            let h = (r.y.1 - r.y.0) as f32;
            if let Some(s) = r.segs.iter_mut().find(|s| c.x.1 as f32 > s.0 as f32 - 1.2 * h && (c.x.0 as f32) < s.1 as f32 + 1.2 * h) { *s = (s.0.min(c.x.0), s.1.max(c.x.1)); }
            r.y = (r.y.0.min(c.y.0), r.y.1.max(c.y.1));
            continue;
        }
        let hit = rows.iter_mut()
            .filter(|r| overlap(r.core, c.core) > 0.5 && (r.core.1 - r.core.0).max(c.core.1 - c.core.0) < 2.5 * (r.core.1 - r.core.0).min(c.core.1 - c.core.0))
            .max_by(|a, b| overlap(a.core, c.core).total_cmp(&overlap(b.core, c.core)));
        match hit {
            Some(r) => {
                // A fragment lying on a chain (part of a broken letter) belongs to it.
                match r.segs.iter_mut().find(|s| c.x.0 < s.1 && c.x.1 > s.0) {
                    Some(s) => *s = (s.0.min(c.x.0), s.1.max(c.x.1)),
                    None => r.segs.push(c.x),
                }
                r.y = (r.y.0.min(c.y.0), r.y.1.max(c.y.1));
            }
            None => rows.push(R { core: c.core, y: c.y, segs: vec![c.x] }),
        }
    }
    // Small marks: extend a segment they touch, or stand alone as a dash in a table.
    for c in comps.iter().filter(|c| c.h() < (0.4 * typ).max(4.0) && c.area >= 3) {
        let (cy, cx0, cx1) = ((c.y0 + c.y1) as f32 / 2.0, c.x0 as f32, c.x1 as f32);
        let Some(r) = rows.iter_mut().find(|r| cy > r.y.0 as f32 - 1.0 && cy < r.y.1 as f32 + 0.15 * typ) else { continue };
        let hh = (r.y.1 - r.y.0) as f32;
        if (c.area as f32) < 0.004 * hh * hh { continue; }
        if let Some(s) = r.segs.iter_mut().find(|s| cx1 > s.0 as f32 - 0.5 * hh && cx0 < s.1 as f32 + 0.5 * hh) {
            *s = (s.0.min(c.x0), s.1.max(c.x1));
        } else if cx1 - cx0 > 0.25 * hh {
            r.segs.push((c.x0, c.x1));
        }
    }
    rows.sort_by(|a, b| (a.core.0 + a.core.1).total_cmp(&(b.core.0 + b.core.1)));
    rows.into_iter().map(|mut r| {
        r.segs.sort();
        // Pieces split only by a dash or a full stop become one again.
        let near = (r.y.1 - r.y.0) as f32 * 1.1;
        let mut segs: Vec<(usize, usize)> = vec![];
        for s in r.segs {
            match segs.last_mut() { Some(l) if (s.0 as f32) < l.1 as f32 + near => l.1 = l.1.max(s.1), _ => segs.push(s) }
        }
        (r.y.0, r.y.1, segs)
    }).collect()
}

/// Resamples one line to LINE_H rows with a triangle filter and evens out its contrast.
pub fn crop(ink: &Img, top: usize, bottom: usize, x0: usize, x1: usize) -> (Vec<f32>, usize) {
    let sy = INK_H / (bottom - top).max(4) as f32;
    let sx = sy * STRETCH;
    let pad = (LINE_H as f32 - INK_H) / 2.0;
    let cw = ((x1 - x0) as f32 * sx + 2.0 * pad).ceil() as usize;
    let taps = |n: usize, s: f32, o: f32, lim: usize| -> Vec<(usize, Vec<f32>)> {
        let rad = (1.0 / s).max(1.0);
        (0..n).map(|i| {
            let c = (i as f32 + 0.5 - pad) / s + o - 0.5;
            let a = (c - rad).ceil();
            let mut v: Vec<f32> = vec![];
            let mut first = 0;
            let mut p = a;
            while p <= c + rad {
                if p >= 0.0 && (p as usize) < lim {
                    if v.is_empty() { first = p as usize; }
                    v.push((1.0 - (p - c).abs() / rad).max(0.0));
                }
                p += 1.0;
            }
            // Weights fall short at the page edge on purpose: outside is paper.
            v.iter_mut().for_each(|q| *q /= rad);
            (first, v)
        }).collect()
    };
    let (ty, tx) = (taps(LINE_H, sy, top as f32, ink.h), taps(cw, sx, x0 as f32, ink.w));
    let mut out = vec![0f32; LINE_H * cw];
    let lo = tx.iter().filter(|t| !t.1.is_empty()).map(|t| t.0).min().unwrap_or(0);
    let hi = tx.iter().map(|t| t.0 + t.1.len()).max().unwrap_or(0).max(lo);
    let mut line = vec![0f32; hi - lo];
    for (r, (y, wy)) in ty.iter().enumerate() {
        line.iter_mut().for_each(|v| *v = 0.0);
        for (k, q) in wy.iter().enumerate() {
            for (l, v) in line.iter_mut().zip(&ink.px[(y + k) * ink.w + lo..(y + k) * ink.w + hi]) { *l += q * v; }
        }
        for (c, (x, wx)) in tx.iter().enumerate() {
            if !wx.is_empty() { out[r * cw + c] = wx.iter().zip(&line[x - lo..]).map(|(a, b)| a * b).sum(); }
        }
    }
    let mut s: Vec<f32> = out.iter().copied().filter(|v| *v > 0.1).collect();
    let lvl = if s.len() < 8 { 1.0 } else {
        let k = s.len() * 9 / 10;
        *s.select_nth_unstable_by(k, |a, b| a.total_cmp(b)).1
    };
    out.iter_mut().for_each(|v| *v = (*v / lvl).min(1.3));
    (out, cw)
}

/// Even lighting and straight lines: the ink image and its threshold image.
pub fn straighten(img: &Img) -> (Img, Vec<bool>) {
    let mut ink = flatten(img);
    let mut bin = binarise(&ink);
    let a = skew(&bin, img.w, img.h);
    if a.abs() >= 0.04 {
        ink = rotate(&ink, a);
        bin = binarise(&ink);
    }
    (ink, bin)
}

/// Letters of two lines that touch come out as one tall blob; cut it where the lines beside it part.
fn part_lines(comps: Vec<Comp>, bin: &[bool], w: usize, typ: f32) -> Vec<Comp> {
    let plain: Vec<Comp> = comps.iter().copied().filter(|c| c.h() >= 0.6 * typ && c.h() <= 1.35 * typ).collect();
    let mut out = Vec::with_capacity(comps.len());
    for c in comps {
        if c.h() < 1.5 * typ || c.h() > 3.6 * typ { out.push(c); continue; }
        let beside = |q: &&Comp| (q.x0 as f32) < c.x1 as f32 + 15.0 * typ && q.x1 as f32 > c.x0 as f32 - 15.0 * typ;
        let near = |a: usize, b: usize| (a as f32 - b as f32).abs() < 0.45 * typ;
        let up: Vec<f32> = plain.iter().filter(beside).filter(|q| near(q.y0, c.y0) && (q.y1 as f32) < c.y1 as f32 - 0.5 * typ).map(|q| q.y1 as f32).collect();
        let low: Vec<f32> = plain.iter().filter(beside).filter(|q| near(q.y1, c.y1) && q.y0 as f32 > c.y0 as f32 + 0.5 * typ).map(|q| q.y0 as f32).collect();
        if up.len() < 3 || low.len() < 3 { out.push(c); continue; }
        let (a, b) = (median(up), median(low));
        let ink = |y: usize| bin[y * w + c.x0..y * w + c.x1].iter().filter(|v| **v).count();
        let (from, to) = ((a.min(b) as usize).saturating_sub(1).max(c.y0 + 1), (a.max(b) as usize + 2).min(c.y1 - 1));
        let Some(y) = (from..to).min_by_key(|y| ink(*y)) else { out.push(c); continue };
        for (y0, y1) in [(c.y0, y), (y, c.y1)] {
            let cols: Vec<usize> = (c.x0..c.x1).filter(|x| (y0..y1).any(|y| bin[y * w + x])).collect();
            if let (Some(x0), Some(x1)) = (cols.first(), cols.last()) { out.push(Comp { x0: *x0, x1: x1 + 1, y0, y1, area: (y0..y1).map(ink).sum() }); }
        }
    }
    out
}

/// Where the margin ends, if something (a stamp up the side, notes) stands in it, clear of the text.
fn margin(comps: &[Comp], w: usize, h: usize, typ: f32) -> Option<usize> {
    let mid: Vec<&Comp> = comps.iter().filter(|c| c.h() >= 0.4 * typ && c.h() <= 5.0 * typ && c.y0 > h / 12 && c.y1 < h - h / 12).collect();
    let lim = w * 3 / 10;
    let mut cover = vec![0u32; w + 1];
    for c in &mid { for x in c.x0..c.x1 { cover[x] += 1; } }
    let (mut best, mut x) = (None, 0);
    while x < lim {
        if cover[x] > 1 { x += 1; continue; }
        let a = x;
        while x < w && cover[x] <= 1 { x += 1; }
        let left = mid.iter().filter(|c| c.x1 <= x).count();
        if (x - a) as f32 >= 0.5 * typ && left >= 8 && left * 4 < mid.len() { best = Some((a + x) / 2); }
    }
    best
}

pub fn read_layout(img: &Img) -> Vec<Row> {
    let (mut ink, mut bin) = straighten(img);
    let mut comps = components(&bin, img.w, img.h);
    if let Some(typ) = typical(&comps, img.w, img.h) {
        if unrule(&mut ink, &mut bin, typ) { comps = components(&bin, img.w, img.h); }
        comps = part_lines(without_seals(comps, typ), &bin, img.w, typ);
    }
    let cut = typical(&comps, img.w, img.h).and_then(|t| margin(&comps, img.w, img.h, t));
    let (side, main): (Vec<Comp>, Vec<Comp>) = comps.into_iter().partition(|c| cut.is_some_and(|x| (c.x0 + c.x1) / 2 < x));
    let rows = |comps: &[Comp]| -> Vec<Row> {
        find_rows(comps, img.w, img.h).into_iter().map(|(top, bottom, segs)| Row {
            top, bottom,
            segs: segs.into_iter().map(|(x0, x1)| { let (crop, cw) = crop(&ink, top, bottom, x0, x1); Seg { x0, x1, crop, cw } }).collect(),
        }).collect()
    };
    let mut out = rows(&main);
    // What stands in the margin joins the line beside it, or makes a line of its own.
    for m in rows(&side) {
        let y = (m.top as f32, m.bottom as f32);
        match out.iter_mut().find(|r| overlap((r.top as f32, r.bottom as f32), y) > 0.6) {
            Some(r) => { r.segs.splice(0..0, m.segs); }
            None => { let i = out.iter().position(|r| r.top + r.bottom > m.top + m.bottom).unwrap_or(out.len()); out.insert(i, m); }
        }
    }
    out
}
