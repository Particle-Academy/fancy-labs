//! Exact-area coverage rasteriser and the grey image type.
use crate::font::Font;

#[derive(Clone)]
pub struct Img {
    pub w: usize,
    pub h: usize,
    pub px: Vec<f32>,
}
impl Img {
    pub fn new(w: usize, h: usize, v: f32) -> Img {
        Img { w, h, px: vec![v; w * h] }
    }
    pub fn to_u8(&self) -> Vec<u8> {
        self.px.iter().map(|v| (v * 255.0 + 0.5).clamp(0.0, 255.0) as u8).collect()
    }
    pub fn from_u8(w: usize, h: usize, d: &[u8]) -> Img {
        Img { w, h, px: d.iter().map(|&v| v as f32 / 255.0).collect() }
    }
}

/// Accumulates signed area; `finish` turns it into coverage added to an image.
pub struct Raster {
    w: usize,
    h: usize,
    acc: Vec<f32>,
}
impl Raster {
    pub fn new(w: usize, h: usize) -> Raster {
        Raster { w, h, acc: vec![0.0; (w + 2) * h] }
    }
    pub fn line(&mut self, x0: f32, y0: f32, x1: f32, y1: f32) {
        if y0 == y1 { return; }
        let (dir, x0, y0, x1, y1) = if y0 < y1 { (1.0, x0, y0, x1, y1) } else { (-1.0, x1, y1, x0, y0) };
        let dxdy = (x1 - x0) / (y1 - y0);
        let mut x = if y0 < 0.0 { x0 - y0 * dxdy } else { x0 };
        let stride = self.w + 2;
        for y in y0.max(0.0) as usize..self.h.min(y1.ceil().max(0.0) as usize) {
            let row = y * stride;
            let dy = ((y + 1) as f32).min(y1) - (y as f32).max(y0);
            let xn = x + dxdy * dy;
            let d = dy * dir;
            let (a, b) = if x < xn { (x, xn) } else { (xn, x) };
            let (a, b) = (a.clamp(0.0, self.w as f32), b.clamp(0.0, self.w as f32));
            let af = a.floor();
            let ai = af as usize;
            let bc = b.ceil();
            let bi = bc as usize;
            if bi <= ai + 1 {
                let xm = 0.5 * (a + b) - af;
                self.acc[row + ai] += d - d * xm;
                self.acc[row + ai + 1] += d * xm;
            } else {
                let s = 1.0 / (b - a);
                let x0f = a - af;
                let a0 = 0.5 * s * (1.0 - x0f) * (1.0 - x0f);
                let x1f = b - bc + 1.0;
                let am = 0.5 * s * x1f * x1f;
                self.acc[row + ai] += d * a0;
                if bi == ai + 2 {
                    self.acc[row + ai + 1] += d * (1.0 - a0 - am);
                } else {
                    let a1 = s * (1.5 - x0f);
                    self.acc[row + ai + 1] += d * (a1 - a0);
                    for xi in ai + 2..bi - 1 { self.acc[row + xi] += d * s; }
                    let a2 = a1 + (bi - ai - 3) as f32 * s;
                    self.acc[row + bi - 1] += d * (1.0 - a2 - am);
                }
                self.acc[row + bi] += d * am;
            }
            x = xn;
        }
    }
    fn quad(&mut self, p0: (f32, f32), p1: (f32, f32), p2: (f32, f32)) {
        let dd = (p0.0 - 2.0 * p1.0 + p2.0).abs() + (p0.1 - 2.0 * p1.1 + p2.1).abs();
        let n = ((dd * 2.0).sqrt().ceil() as usize).clamp(1, 16);
        let mut q = p0;
        for i in 1..=n {
            let t = i as f32 / n as f32;
            let u = 1.0 - t;
            let r = (u * u * p0.0 + 2.0 * u * t * p1.0 + t * t * p2.0, u * u * p0.1 + 2.0 * u * t * p1.1 + t * t * p2.1);
            self.line(q.0, q.1, r.0, r.1);
            q = r;
        }
    }
    /// Adds a contour given in pixels (y down); quadratic with implied on-curve points.
    pub fn contour(&mut self, c: &[(f32, f32, bool)]) {
        let n = c.len();
        let mid = |a: (f32, f32, bool), b: (f32, f32, bool)| (0.5 * (a.0 + b.0), 0.5 * (a.1 + b.1));
        let (start, first) = match c.iter().position(|p| p.2) {
            Some(i) => ((c[i].0, c[i].1), i),
            None => (mid(c[n - 1], c[0]), n - 1),
        };
        let mut cur = start;
        let mut ctrl: Option<(f32, f32, bool)> = None;
        for k in 1..=n {
            let p = c[(first + k) % n];
            if k == n && p.2 {
                match ctrl { Some(q) => self.quad(cur, (q.0, q.1), start), None => self.line(cur.0, cur.1, start.0, start.1) }
                return;
            }
            match (ctrl, p.2) {
                (None, true) => { self.line(cur.0, cur.1, p.0, p.1); cur = (p.0, p.1); }
                (None, false) => ctrl = Some(p),
                (Some(q), true) => { self.quad(cur, (q.0, q.1), (p.0, p.1)); cur = (p.0, p.1); ctrl = None; }
                (Some(q), false) => { let m = mid(q, p); self.quad(cur, (q.0, q.1), m); cur = m; ctrl = Some(p); }
            }
        }
        if let Some(q) = ctrl { self.quad(cur, (q.0, q.1), start); } else { self.line(cur.0, cur.1, start.0, start.1); }
    }
    /// Takes the larger of the image's ink and this coverage, at an offset.
    pub fn finish(self, img: &mut Img, ox: i32, oy: i32) {
        for y in 0..self.h {
            let ty = y as i32 + oy;
            if ty < 0 || ty >= img.h as i32 { continue; }
            let mut s = 0.0;
            for x in 0..self.w {
                s += self.acc[y * (self.w + 2) + x];
                let tx = x as i32 + ox;
                if tx >= 0 && tx < img.w as i32 {
                    let p = &mut img.px[ty as usize * img.w + tx as usize];
                    *p = p.max(s.abs().min(1.0));
                }
            }
        }
    }
}

/// Rotation about a centre, in pixels.
#[derive(Clone, Copy)]
pub struct Rot { pub s: f32, pub c: f32, pub cx: f32, pub cy: f32 }
impl Rot {
    pub fn new(deg: f32, cx: f32, cy: f32) -> Rot {
        // Series instead of libm, so the pages are the same on every platform.
        let a = deg * 0.017_453_292;
        Rot { s: a - a * a * a / 6.0, c: 1.0 - a * a / 2.0 + a * a * a * a / 24.0, cx, cy }
    }
    pub fn apply(&self, x: f32, y: f32) -> (f32, f32) {
        let (dx, dy) = (x - self.cx, y - self.cy);
        (self.cx + dx * self.c - dy * self.s, self.cy + dx * self.s + dy * self.c)
    }
}

/// Draws text with its baseline starting at (x, y) in pixels, `size` pixels to the em, `track` ems of extra space between letters. Returns the end x.
pub fn draw_text(img: &mut Img, font: &Font, s: &str, x: f32, y: f32, size: f32, track: f32, rot: &Rot) -> f32 {
    let k = size / font.upem;
    let mut pen = x;
    for ch in s.chars() {
        let g = font.gid(ch);
        let mut cs = font.outline(g);
        let (mut x0, mut y0, mut x1, mut y1) = (f32::MAX, f32::MAX, f32::MIN, f32::MIN);
        for c in cs.iter_mut() {
            for p in c.iter_mut() {
                let (px, py) = rot.apply(pen + p.0 * k, y - p.1 * k);
                p.0 = px;
                p.1 = py;
                x0 = x0.min(px); x1 = x1.max(px); y0 = y0.min(py); y1 = y1.max(py);
            }
        }
        if x1 > x0 && x1 - x0 < 4000.0 && y1 - y0 < 4000.0 {
            let (ox, oy) = (x0.floor(), y0.floor());
            let mut r = Raster::new((x1 - ox).ceil() as usize + 1, (y1 - oy).ceil() as usize + 1);
            for c in cs.iter_mut() {
                for p in c.iter_mut() { p.0 -= ox; p.1 -= oy; }
                r.contour(c);
            }
            r.finish(img, ox as i32, oy as i32);
        }
        pen += (font.advance(g) + track) * size;
    }
    pen
}
