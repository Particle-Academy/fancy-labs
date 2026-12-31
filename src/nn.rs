//! The network: layers with hand-written gradients, CTC loss, Adam, and the 8-bit file format.
use crate::gemm::{gemm, Pack, M};
use crate::rng::Rng;

/// Channels by height by width, contiguous.
#[derive(Clone, Default)]
pub struct T { pub c: usize, pub h: usize, pub w: usize, pub d: Vec<f32> }
impl T {
    pub fn new(c: usize, h: usize, w: usize) -> T { T { c, h, w, d: vec![0.0; c * h * w] } }
}

#[derive(Clone, Copy, Debug, PartialEq)]
pub enum Layer {
    /// in, out, kernel h/w, stride h/w, padding h/w
    Conv { i: usize, o: usize, kh: usize, kw: usize, sh: usize, sw: usize, ph: usize, pw: usize },
    /// One filter per channel along the width.
    Depth { c: usize, k: usize, dil: usize },
    Norm { c: usize },
    Relu,
    Push,
    Add,
}
use Layer::*;
impl Layer {
    fn weights(&self) -> usize {
        match *self { Conv { i, o, kh, kw, .. } => i * o * kh * kw + o, Depth { c, k, .. } => c * k + c, Norm { c } => 2 * c, _ => 0 }
    }
}

pub struct Net {
    pub layers: Vec<Layer>,
    pub w: Vec<f32>,
    /// Running mean and variance of every Norm layer.
    pub stats: Vec<f32>,
}

/// `front`: channels after the second convolution; `width`: channels of the line features.
pub fn architecture(classes: usize, width: usize, blocks: usize, front: usize) -> Vec<Layer> {
    let c = |i, o, kh, kw, sh, sw, ph, pw| Conv { i, o, kh, kw, sh, sw, ph, pw };
    let (a, b, d) = (front / 2, front, front * 3);
    let mut l = vec![];
    for k in [c(1, a, 3, 3, 2, 2, 1, 1), c(a, b, 3, 3, 1, 1, 1, 1), c(b, 2 * b, 3, 3, 2, 2, 1, 1), c(2 * b, 2 * b, 3, 3, 1, 1, 1, 1),
        c(2 * b, d, 3, 3, 2, 1, 1, 1), c(d, width, 4, 3, 1, 1, 0, 1)] {
        let Conv { o, .. } = k else { unreachable!() };
        l.extend([k, Norm { c: o }, Relu]);
    }
    for i in 0..blocks {
        let dil = [1, 1, 2, 1, 4, 1, 2, 1][i % 8];
        l.extend([Push, Depth { c: width, k: 7, dil }, Norm { c: width }, c(width, width, 1, 1, 1, 1, 0, 0), Norm { c: width }, Relu, Add]);
    }
    l.push(c(width, classes, 1, 1, 1, 1, 0, 0));
    l
}

/// What a layer must remember for the backward pass.
#[derive(Default)]
struct Memo { x: T, mean: Vec<f32>, inv: Vec<f32> }
#[derive(Default)]
pub struct Work { memo: Vec<Memo>, pk: Pack, u: Vec<f32>, v: Vec<f32> }

const TILE: usize = 384;

fn out_size(n: usize, k: usize, s: usize, p: usize) -> usize { (n + 2 * p - k) / s + 1 }

#[allow(clippy::too_many_arguments)]
fn unfold(x: &T, u: &mut [f32], nb: usize, oh: usize, w0: usize, k: (usize, usize), s: (usize, usize), p: (usize, usize)) {
    let mut r = 0;
    for ci in 0..x.c { for ky in 0..k.0 {
        let y = (oh * s.0 + ky) as isize - p.0 as isize;
        for kx in 0..k.1 {
            let dst = &mut u[r * nb..r * nb + nb];
            r += 1;
            if y < 0 || y >= x.h as isize { dst.fill(0.0); continue; }
            let row = &x.d[(ci * x.h + y as usize) * x.w..][..x.w];
            let base = (w0 * s.1 + kx) as isize - p.1 as isize;
            if s.1 == 1 {
                let lead = (-base).clamp(0, nb as isize) as usize;
                let end = (x.w as isize - base).clamp(lead as isize, nb as isize) as usize;
                dst[..lead].fill(0.0);
                dst[end..].fill(0.0);
                if end > lead { dst[lead..end].copy_from_slice(&row[(base + lead as isize) as usize..(base + end as isize) as usize]); }
            } else {
                for (n, v) in dst.iter_mut().enumerate() {
                    let q = base + (n * s.1) as isize;
                    *v = if q >= 0 && q < x.w as isize { row[q as usize] } else { 0.0 };
                }
            }
        }
    } }
}
#[allow(clippy::too_many_arguments)]
fn fold(g: &mut T, u: &[f32], nb: usize, oh: usize, w0: usize, k: (usize, usize), s: (usize, usize), p: (usize, usize)) {
    let mut r = 0;
    for ci in 0..g.c { for ky in 0..k.0 {
        let y = (oh * s.0 + ky) as isize - p.0 as isize;
        for kx in 0..k.1 {
            let src = &u[r * nb..r * nb + nb];
            r += 1;
            if y < 0 || y >= g.h as isize { continue; }
            let gw = g.w;
            let row = &mut g.d[(ci * g.h + y as usize) * gw..][..gw];
            let base = (w0 * s.1 + kx) as isize - p.1 as isize;
            for (n, v) in src.iter().enumerate() {
                let q = base + (n * s.1) as isize;
                if q >= 0 && q < gw as isize { row[q as usize] += v; }
            }
        }
    } }
}

impl Net {
    pub fn new(layers: Vec<Layer>, seed: u64) -> Net {
        let mut r = Rng::new(seed);
        let mut w = vec![];
        let mut stats = vec![];
        for l in &layers {
            match *l {
                Conv { i, o, kh, kw, .. } => {
                    let s = (2.0 / (i * kh * kw) as f32).sqrt();
                    w.extend((0..i * o * kh * kw).map(|_| r.gauss() * s));
                    w.extend(vec![0.0; o]);
                }
                Depth { c, k, .. } => {
                    let s = (1.0 / k as f32).sqrt();
                    w.extend((0..c * k).map(|_| r.gauss() * s));
                    w.extend(vec![0.0; c]);
                }
                Norm { c } => {
                    w.extend(vec![1.0; c]);
                    w.extend(vec![0.0; c]);
                    stats.extend(vec![0.0; c]);
                    stats.extend(vec![1.0; c]);
                }
                _ => {}
            }
        }
        Net { layers, w, stats }
    }
    /// Adds up the layers' multiplications for one input of this width.
    pub fn macs(&self, mut w: usize) -> usize {
        let (mut h, mut t) = (32, 0);
        for l in &self.layers {
            match *l {
                Conv { i, o, kh, kw, sh, sw, ph, pw } => { h = out_size(h, kh, sh, ph); w = out_size(w, kw, sw, pw); t += i * o * kh * kw * h * w; }
                Depth { c, k, .. } => t += c * k * h * w,
                _ => {}
            }
        }
        t
    }
    /// `batch`: use and record this batch's own mean and variance, and keep what `backward` needs.
    pub fn forward(&self, x: T, wk: &mut Work, mut batch: Option<&mut Vec<f32>>) -> T {
        let mut x = x;
        let (mut at, mut st) = (0, 0);
        let mut stack: Vec<T> = vec![];
        let train = batch.is_some();
        if train { wk.memo.clear(); }
        for l in &self.layers {
            let w = &self.w[at..at + l.weights()];
            at += l.weights();
            let mut memo = Memo::default();
            let y = match *l {
                Conv { i, o, kh, kw, sh, sw, ph, pw } => {
                    let mut y = T::new(o, out_size(x.h, kh, sh, ph), out_size(x.w, kw, sw, pw));
                    let kk = i * kh * kw;
                    let (bias, plane) = (&w[kk * o..], y.h * y.w);
                    for c in 0..o { y.d[c * plane..(c + 1) * plane].fill(bias[c]); }
                    for oh in 0..y.h { for w0 in (0..y.w).step_by(TILE) {
                        let nb = TILE.min(y.w - w0);
                        let at = oh * y.w + w0;
                        let wm = M { d: &w[..kk * o], rs: kk, cs: 1 };
                        if kh * kw == 1 && sh * sw == 1 {
                            gemm(o, nb, kk, wm, M { d: &x.d[at..], rs: plane, cs: 1 }, &mut y.d[at..], plane, &mut wk.pk);
                        } else {
                            wk.u.resize(kk * TILE, 0.0);
                            unfold(&x, &mut wk.u, nb, oh, w0, (kh, kw), (sh, sw), (ph, pw));
                            gemm(o, nb, kk, wm, M { d: &wk.u, rs: nb, cs: 1 }, &mut y.d[at..], plane, &mut wk.pk);
                        }
                    } }
                    if train { memo.x = x; }
                    y
                }
                Depth { c, k, dil } => {
                    let mut y = T::new(c, x.h, x.w);
                    let n = x.w;
                    for ci in 0..c {
                        let (src, dst) = (&x.d[ci * n..(ci + 1) * n], &mut y.d[ci * n..(ci + 1) * n]);
                        dst.fill(w[c * k + ci]);
                        for j in 0..k { axpy_shift(dst, src, (j as isize - (k / 2) as isize) * dil as isize, w[ci * k + j]); }
                    }
                    if train { memo.x = x; }
                    y
                }
                Norm { c } => {
                    let mut y = x;
                    let n = y.h * y.w;
                    for ci in 0..c {
                        let row = &mut y.d[ci * n..(ci + 1) * n];
                        let (m, v) = match batch.as_mut() {
                            Some(s) => {
                                let m = sum(row) / n as f32;
                                let v = row.chunks(4096).map(|q| { let mut a = [0f32; 8]; for z in q.chunks(8) { for (p, e) in a.iter_mut().zip(z) { let t = e - m; *p += t * t; } } a.iter().sum::<f32>() }).sum::<f32>() / n as f32;
                                s[st + ci] = m;
                                s[st + c + ci] = v;
                                (m, v)
                            }
                            None => (self.stats[st + ci], self.stats[st + c + ci]),
                        };
                        let inv = 1.0 / (v + 1e-4).sqrt();
                        if train {
                            for p in row.iter_mut() { *p = (*p - m) * inv; }
                            memo.mean.push(m);
                            memo.inv.push(inv);
                        }
                    }
                    if train { memo.x = y.clone(); }
                    for ci in 0..c {
                        let (g, b) = (w[ci], w[c + ci]);
                        let row = &mut y.d[ci * n..(ci + 1) * n];
                        if train { for p in row { *p = *p * g + b; } }
                        else {
                            let inv = g / (self.stats[st + c + ci] + 1e-4).sqrt();
                            let b = b - self.stats[st + ci] * inv;
                            for p in row { *p = *p * inv + b; }
                        }
                    }
                    st += 2 * c;
                    y
                }
                Relu => {
                    let mut y = x;
                    for p in y.d.iter_mut() { *p = p.max(0.0); }
                    if train { memo.x = y.clone(); }
                    y
                }
                Push => { stack.push(x.clone()); x }
                Add => {
                    let s = stack.pop().unwrap();
                    let mut y = x;
                    for (p, q) in y.d.iter_mut().zip(&s.d) { *p += q; }
                    y
                }
            };
            if train { wk.memo.push(memo); }
            x = y;
        }
        x
    }
    /// Adds the gradient of every weight to `gw`, given the gradient of the output.
    pub fn backward(&self, mut g: T, wk: &mut Work, gw: &mut [f32]) {
        let mut at = self.w.len();
        let mut stack: Vec<T> = vec![];
        for (n, l) in self.layers.iter().enumerate().rev() {
            at -= l.weights();
            let w = &self.w[at..at + l.weights()];
            let dw = &mut gw[at..at + l.weights()];
            let memo = std::mem::take(&mut wk.memo[n]);
            g = match *l {
                Conv { i, o, kh, kw, sh, sw, ph, pw } => {
                    let kk = i * kh * kw;
                    let plane = g.h * g.w;
                    for c in 0..o { dw[kk * o + c] += sum(&g.d[c * plane..(c + 1) * plane]); }
                    let mut dx = T::new(i, memo.x.h, memo.x.w);
                    wk.u.resize(kk * TILE, 0.0);
                    for oh in 0..g.h { for w0 in (0..g.w).step_by(TILE) {
                        let nb = TILE.min(g.w - w0);
                        let at = oh * g.w + w0;
                        let gm = M { d: &g.d[at..], rs: plane, cs: 1 };
                        unfold(&memo.x, &mut wk.u, nb, oh, w0, (kh, kw), (sh, sw), (ph, pw));
                        gemm(o, kk, nb, gm, M { d: &wk.u, rs: 1, cs: nb }, dw, kk, &mut wk.pk);
                        if n > 0 {
                            wk.v.clear();
                            wk.v.resize(kk * nb, 0.0);
                            gemm(kk, nb, o, M { d: &w[..kk * o], rs: 1, cs: kk }, gm, &mut wk.v, nb, &mut wk.pk);
                            fold(&mut dx, &wk.v, nb, oh, w0, (kh, kw), (sh, sw), (ph, pw));
                        }
                    } }
                    dx
                }
                Depth { c, k, dil } => {
                    let n = g.w;
                    let mut dx = T::new(c, g.h, n);
                    for ci in 0..c {
                        let (gr, xr) = (&g.d[ci * n..(ci + 1) * n], &memo.x.d[ci * n..(ci + 1) * n]);
                        dw[c * k + ci] += sum(gr);
                        for j in 0..k {
                            let s = (j as isize - (k / 2) as isize) * dil as isize;
                            dw[ci * k + j] += dot_shift(gr, xr, s);
                            axpy_shift(&mut dx.d[ci * n..(ci + 1) * n], gr, -s, w[ci * k + j]);
                        }
                    }
                    dx
                }
                Norm { c } => {
                    let n = g.h * g.w;
                    for ci in 0..c {
                        let gr = &mut g.d[ci * n..(ci + 1) * n];
                        let z = &memo.x.d[ci * n..(ci + 1) * n];
                        let s = sum(gr);
                        let q = dot_shift(gr, z, 0);
                        dw[ci] += q;
                        dw[c + ci] += s;
                        let k = w[ci] * memo.inv[ci];
                        let (ms, mq) = (s / n as f32, q / n as f32);
                        for (p, e) in gr.iter_mut().zip(z) { *p = k * (*p - ms - mq * e); }
                    }
                    g
                }
                Relu => { for (p, q) in g.d.iter_mut().zip(&memo.x.d) { if *q <= 0.0 { *p = 0.0; } } g }
                Add => { stack.push(g.clone()); g }
                Push => { let s = stack.pop().unwrap(); for (p, q) in g.d.iter_mut().zip(&s.d) { *p += q; } g }
            };
        }
    }
    /// Folds every Norm layer into the layer before it, for shipping.
    pub fn fused(&self) -> Net {
        let (mut layers, mut w) = (vec![], vec![]);
        let (mut at, mut st) = (0, 0);
        let mut last = 0;
        for l in &self.layers {
            let n = l.weights();
            if let Norm { c } = *l {
                let per = (w.len() - last - c) / c;
                for ci in 0..c {
                    let k = self.w[at + ci] / (self.stats[st + c + ci] + 1e-4).sqrt();
                    for v in &mut w[last + ci * per..last + (ci + 1) * per] { *v *= k; }
                    let b = &mut w[last + c * per + ci];
                    *b = (*b - self.stats[st + ci]) * k + self.w[at + c + ci];
                }
                st += 2 * c;
            } else {
                if n > 0 { last = w.len(); }
                w.extend_from_slice(&self.w[at..at + n]);
                layers.push(*l);
            }
            at += n;
        }
        Net { layers, w, stats: vec![] }
    }
}

fn sum(x: &[f32]) -> f32 {
    x.chunks(4096).map(|q| { let mut a = [0f32; 16]; for z in q.chunks(16) { for (p, e) in a.iter_mut().zip(z) { *p += e; } } a.iter().sum::<f32>() }).sum()
}
/// dst[n] += k * src[n + s], where src exists.
fn axpy_shift(dst: &mut [f32], src: &[f32], s: isize, k: f32) {
    let n = dst.len();
    let a = s.unsigned_abs().min(n);
    let (d, r) = if s >= 0 { (&mut dst[..n - a], &src[a..]) } else { (&mut dst[a..], &src[..n - a]) };
    for (p, q) in d.iter_mut().zip(r) { *p += k * q; }
}
/// Sum of g[n] * x[n + s].
fn dot_shift(g: &[f32], x: &[f32], s: isize) -> f32 {
    let n = g.len();
    let a = s.unsigned_abs().min(n);
    let (g, x) = if s >= 0 { (&g[..n - a], &x[a..]) } else { (&g[a..], &x[..n - a]) };
    let mut t = [0f32; 16];
    for (p, q) in g.chunks_exact(16).zip(x.chunks_exact(16)) { for i in 0..16 { t[i] += p[i] * q[i]; } }
    let r = g.len() / 16 * 16;
    t.iter().sum::<f32>() + g[r..].iter().zip(&x[r..]).map(|(a, b)| a * b).sum::<f32>()
}

/// CTC over frames `t0..t1` of the logits (class 0 is blank). Returns the loss, or None if the label
/// cannot fit, and writes the gradient (softmax minus posterior) times `scale` into `g`.
pub fn ctc(logits: &T, t0: usize, t1: usize, label: &[u16], g: &mut T, scale: f32) -> Option<f32> {
    let (k, w, n) = (logits.c, logits.w, t1 - t0);
    let need = label.len() + label.windows(2).filter(|p| p[0] == p[1]).count();
    if n < need || n == 0 { return None; }
    let mut p = vec![0f64; n * k];
    for t in 0..n {
        let row = &mut p[t * k..(t + 1) * k];
        let mut mx = f32::MIN;
        for c in 0..k { mx = mx.max(logits.d[c * w + t0 + t]); }
        let mut s = 0.0;
        for c in 0..k { row[c] = ((logits.d[c * w + t0 + t] - mx) as f64).exp(); s += row[c]; }
        for v in row.iter_mut() { *v = (*v / s).max(1e-30); }
    }
    let m = 2 * label.len() + 1;
    let sym = |s: usize| if s % 2 == 0 { 0 } else { label[s / 2] as usize };
    let mut a = vec![0f64; n * m];
    let mut loss = 0.0;
    for t in 0..n {
        for s in 0..m {
            let v = if t == 0 { (s < 2) as u8 as f64 } else {
                let q = &a[(t - 1) * m..];
                let mut v = q[s];
                if s > 0 { v += q[s - 1]; }
                if s > 1 && s % 2 == 1 && sym(s) != sym(s - 2) { v += q[s - 2]; }
                v
            };
            a[t * m + s] = v * p[t * k + sym(s)];
        }
        // States that can no longer finish in time only steal precision.
        let left = 2 * (n - t);
        for s in 0..m.saturating_sub(left) { a[t * m + s] = 0.0; }
        let z: f64 = a[t * m..(t + 1) * m].iter().sum();
        if z <= 0.0 || !z.is_finite() { return None; }
        loss -= z.ln();
        for v in &mut a[t * m..(t + 1) * m] { *v /= z; }
    }
    let end = a[(n - 1) * m + m - 1] + if m > 1 { a[(n - 1) * m + m - 2] } else { 0.0 };
    if end <= 0.0 { return None; }
    loss -= end.ln();
    let mut b = vec![0f64; m];
    b[m - 1] = 1.0;
    if m > 1 { b[m - 2] = 1.0; }
    let mut post = vec![0f64; k];
    for t in (0..n).rev() {
        post.fill(0.0);
        let z: f64 = (0..m).map(|s| a[t * m + s] * b[s]).sum();
        for s in 0..m { post[sym(s)] += a[t * m + s] * b[s] / z; }
        for c in 0..k { g.d[c * w + t0 + t] = ((p[t * k + c] - post[c]) as f32) * scale; }
        if t == 0 { break; }
        let mut q = vec![0f64; m];
        let mut zz = 0.0;
        for s in 0..m {
            let f = |j: usize| b[j] * p[t * k + sym(j)];
            let mut v = f(s);
            if s + 1 < m { v += f(s + 1); }
            if s + 2 < m && s % 2 == 1 && sym(s) != sym(s + 2) { v += f(s + 2); }
            q[s] = v;
            zz += v;
        }
        for v in q.iter_mut() { *v /= zz; }
        b = q;
    }
    Some(loss as f32)
}

/// Best class per frame, repeats merged, blanks dropped; with the mean probability of the kept frames.
pub fn greedy(l: &T, t0: usize, t1: usize) -> (Vec<u16>, f32) {
    let (mut out, mut last, mut conf, mut n) = (vec![], 0, 0.0, 0);
    for t in t0..t1 {
        let (mut b, mut bv) = (0, f32::MIN);
        for c in 0..l.c { let v = l.d[c * l.w + t]; if v > bv { bv = v; b = c; } }
        if b != 0 && b != last {
            let s: f32 = (0..l.c).map(|c| (l.d[c * l.w + t] - bv).exp()).sum();
            conf += 1.0 / s;
            n += 1;
            out.push(b as u16);
        }
        last = b;
    }
    (out, conf / n.max(1) as f32)
}

pub struct Adam { pub m: Vec<f32>, pub v: Vec<f32>, pub t: u64 }
impl Adam {
    pub fn new(n: usize) -> Adam { Adam { m: vec![0.0; n], v: vec![0.0; n], t: 0 } }
    pub fn step(&mut self, w: &mut [f32], g: &mut [f32], lr: f32, clip: f32) -> f32 {
        let norm = g.iter().map(|v| (*v as f64) * (*v as f64)).sum::<f64>().sqrt() as f32;
        if !norm.is_finite() { return norm; }
        let k = if norm > clip { clip / norm } else { 1.0 };
        self.t += 1;
        let (b1, b2) = (0.9f32, 0.99f32);
        let c1 = 1.0 - b1.powi(self.t.min(10_000) as i32);
        let c2 = 1.0 - b2.powi(self.t.min(10_000) as i32);
        for i in 0..w.len() {
            let q = g[i] * k;
            self.m[i] = b1 * self.m[i] + (1.0 - b1) * q;
            self.v[i] = b2 * self.v[i] + (1.0 - b2) * q * q;
            w[i] -= lr * ((self.m[i] / c1) / ((self.v[i] / c2).sqrt() + 1e-8) + 1e-3 * w[i]);
        }
        norm
    }
}

// ---- files ----
fn put(o: &mut Vec<u8>, v: usize) { o.extend((v as u32).to_le_bytes()); }
struct Rd<'a>(&'a [u8]);
impl Rd<'_> {
    fn u(&mut self) -> Option<usize> { let (a, b) = self.0.split_at_checked(4)?; self.0 = b; Some(u32::from_le_bytes(a.try_into().ok()?) as usize) }
    fn f(&mut self, n: usize) -> Option<Vec<f32>> {
        let (a, b) = self.0.split_at_checked(n.checked_mul(4)?)?;
        self.0 = b;
        Some(a.chunks(4).map(|c| f32::from_le_bytes([c[0], c[1], c[2], c[3]])).collect())
    }
}
fn put_layers(o: &mut Vec<u8>, l: &[Layer]) {
    put(o, l.len());
    for q in l {
        let v: Vec<usize> = match *q {
            Conv { i, o, kh, kw, sh, sw, ph, pw } => vec![0, i, o, kh, kw, sh, sw, ph, pw],
            Depth { c, k, dil } => vec![1, c, k, dil], Norm { c } => vec![2, c], Relu => vec![3], Push => vec![4], Add => vec![5],
        };
        v.into_iter().for_each(|x| put(o, x));
    }
}
fn get_layers(r: &mut Rd) -> Option<Vec<Layer>> {
    (0..r.u()?.min(1000)).map(|_| Some(match r.u()? {
        0 => Conv { i: r.u()?, o: r.u()?, kh: r.u()?, kw: r.u()?, sh: r.u()?, sw: r.u()?, ph: r.u()?, pw: r.u()? },
        1 => Depth { c: r.u()?, k: r.u()?, dil: r.u()? },
        2 => Norm { c: r.u()? }, 3 => Relu, 4 => Push, 5 => Add, _ => return None,
    })).collect()
}
/// Training checkpoint, full precision with the optimiser state.
pub fn save_ckpt(n: &Net, a: &Adam) -> Vec<u8> {
    let mut o = b"OCRC".to_vec();
    put(&mut o, a.t as usize);
    put_layers(&mut o, &n.layers);
    for v in [&n.w, &n.stats, &a.m, &a.v] { put(&mut o, v.len()); v.iter().for_each(|x| o.extend(x.to_le_bytes())); }
    o
}
pub fn load_ckpt(d: &[u8]) -> Option<(Net, Adam)> {
    let mut r = Rd(d.strip_prefix(b"OCRC")?);
    let t = r.u()? as u64;
    let layers = get_layers(&mut r)?;
    let mut f = || { let n = r.u()?; r.f(n) };
    let (w, stats, m, v) = (f()?, f()?, f()?, f()?);
    Some((Net { layers, w, stats }, Adam { m, v, t }))
}
/// Shipping format: 8-bit weights with one scale per output channel; biases stay 32-bit.
pub fn save_q8(n: &Net) -> Vec<u8> {
    let n = n.fused();
    let mut o = b"OCR8".to_vec();
    put_layers(&mut o, &n.layers);
    let mut at = 0;
    for l in &n.layers {
        let k = l.weights();
        if k == 0 { continue; }
        let c = match *l { Conv { o, .. } => o, Depth { c, .. } => c, _ => unreachable!() };
        let per = (k - c) / c;
        for ci in 0..c {
            let row = &n.w[at + ci * per..at + (ci + 1) * per];
            let s = row.iter().fold(1e-12f32, |a, v| a.max(v.abs())) / 127.0;
            o.extend(s.to_le_bytes());
            o.extend(n.w[at + c * per + ci].to_le_bytes());
            o.extend(row.iter().map(|v| (v / s).round() as i8 as u8));
        }
        at += k;
    }
    o
}
pub fn load_q8(d: &[u8]) -> Option<Net> {
    let mut r = Rd(d.strip_prefix(b"OCR8")?);
    let layers = get_layers(&mut r)?;
    let mut w = vec![];
    for l in &layers {
        let k = l.weights();
        if k == 0 { continue; }
        let c = match *l { Conv { o, .. } => o, Depth { c, .. } => c, _ => return None };
        let per = (k - c) / c;
        let mut bias = vec![];
        for _ in 0..c {
            let s = r.f(2)?;
            bias.push(s[1]);
            let (a, b) = r.0.split_at_checked(per)?;
            r.0 = b;
            w.extend(a.iter().map(|&v| v as i8 as f32 * s[0]));
        }
        w.extend(bias);
    }
    Some(Net { layers, w, stats: vec![] })
}
