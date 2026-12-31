//! A TrueType reader: just enough to get outlines and advance widths.
pub struct Font {
    data: Vec<u8>,
    glyf: usize,
    loca: usize,
    loca_long: bool,
    hmtx: usize,
    n_hm: usize,
    n_glyphs: usize,
    cmap: usize,
    cmap_fmt: u16,
    pub upem: f32,
    pub name: String,
}
/// One contour: (x, y, on-curve) in font units, y up.
pub type Contour = Vec<(f32, f32, bool)>;

fn u16at(d: &[u8], o: usize) -> usize {
    if o + 2 > d.len() { return 0; }
    (d[o] as usize) << 8 | d[o + 1] as usize
}
fn i16at(d: &[u8], o: usize) -> i32 {
    u16at(d, o) as u16 as i16 as i32
}
fn u32at(d: &[u8], o: usize) -> usize {
    u16at(d, o) << 16 | u16at(d, o + 2)
}

/// How many faces the file holds (more than one for a .ttc collection).
pub fn face_count(d: &[u8]) -> usize {
    if d.len() > 12 && &d[..4] == b"ttcf" { u32at(d, 8) } else { 1 }
}

impl Font {
    pub fn parse(data: Vec<u8>, index: usize, name: &str) -> Option<Font> {
        if data.len() < 12 { return None; }
        let base = if &data[..4] == b"ttcf" { u32at(&data, 12 + 4 * index) } else { 0 };
        let n = u16at(&data, base + 4);
        let table = |tag: &[u8]| -> Option<usize> {
            for i in 0..n {
                let r = base + 12 + 16 * i;
                if data.get(r..r + 4)? == tag { return Some(u32at(&data, r + 8)); }
            }
            None
        };
        let (glyf, loca) = (table(b"glyf")?, table(b"loca")?);
        let (head, hhea, hmtx, maxp) = (table(b"head")?, table(b"hhea")?, table(b"hmtx")?, table(b"maxp")?);
        let cm = table(b"cmap")?;
        let (mut cmap, mut cmap_fmt) = (0, 0u16);
        for i in 0..u16at(&data, cm + 2) {
            let r = cm + 4 + 8 * i;
            let (pid, eid) = (u16at(&data, r), u16at(&data, r + 2));
            let off = cm + u32at(&data, r + 4);
            let fmt = u16at(&data, off) as u16;
            let unicode = pid == 0 || (pid == 3 && (eid == 1 || eid == 10));
            if unicode && (fmt == 4 || fmt == 12) && fmt >= cmap_fmt {
                cmap = off;
                cmap_fmt = fmt;
            }
        }
        if cmap == 0 { return None; }
        Some(Font {
            glyf, loca, hmtx, cmap, cmap_fmt,
            loca_long: u16at(&data, head + 50) != 0,
            upem: u16at(&data, head + 18).max(1) as f32,
            n_hm: u16at(&data, hhea + 34).max(1),
            n_glyphs: u16at(&data, maxp + 4),
            name: name.to_string(),
            data,
        })
    }
    pub fn gid(&self, c: char) -> usize {
        let (d, t, c) = (&self.data, self.cmap, c as usize);
        if self.cmap_fmt == 12 {
            for i in 0..u32at(d, t + 12) {
                let g = t + 16 + 12 * i;
                let (a, b) = (u32at(d, g), u32at(d, g + 4));
                if c >= a && c <= b { return u32at(d, g + 8) + c - a; }
            }
            return 0;
        }
        let sx2 = u16at(d, t + 6);
        for i in 0..sx2 / 2 {
            if u16at(d, t + 14 + 2 * i) >= c {
                let start = u16at(d, t + 16 + sx2 + 2 * i);
                if start > c { return 0; }
                let delta = u16at(d, t + 16 + 2 * sx2 + 2 * i);
                let rp = t + 16 + 3 * sx2 + 2 * i;
                let ro = u16at(d, rp);
                if ro == 0 { return (c + delta) & 0xFFFF; }
                let g = u16at(d, rp + ro + 2 * (c - start));
                return if g == 0 { 0 } else { (g + delta) & 0xFFFF };
            }
        }
        0
    }
    pub fn has(&self, c: char) -> bool {
        c == ' ' || { let g = self.gid(c); g != 0 && !self.outline(g).is_empty() }
    }
    /// Advance width as a share of the em.
    pub fn advance(&self, gid: usize) -> f32 {
        u16at(&self.data, self.hmtx + 4 * gid.min(self.n_hm - 1)) as f32 / self.upem
    }
    pub fn width(&self, s: &str) -> f32 {
        s.chars().map(|c| self.advance(self.gid(c))).sum()
    }
    pub fn outline(&self, gid: usize) -> Vec<Contour> {
        let mut out = vec![];
        self.outline_into(gid, [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], 0, &mut out);
        out
    }
    fn outline_into(&self, gid: usize, m: [f32; 6], depth: usize, out: &mut Vec<Contour>) {
        if gid >= self.n_glyphs || depth > 5 { return; }
        let d = &self.data;
        let (a, b) = if self.loca_long {
            (u32at(d, self.loca + 4 * gid), u32at(d, self.loca + 4 * gid + 4))
        } else {
            (2 * u16at(d, self.loca + 2 * gid), 2 * u16at(d, self.loca + 2 * gid + 2))
        };
        if b <= a || self.glyf + a + 10 > d.len() { return; }
        let g = self.glyf + a;
        let nc = i16at(d, g);
        let mut p = g + 10;
        if nc < 0 {
            loop {
                let flags = u16at(d, p);
                let sub = u16at(d, p + 2);
                p += 4;
                let (dx, dy);
                if flags & 1 != 0 { dx = i16at(d, p); dy = i16at(d, p + 2); p += 4; }
                else { dx = d[p] as i8 as i32; dy = d[p + 1] as i8 as i32; p += 2; }
                let f = |o: usize| i16at(d, o) as f32 / 16384.0;
                let mut t = [1.0, 0.0, 0.0, 1.0];
                if flags & 8 != 0 { t[0] = f(p); t[3] = t[0]; p += 2; }
                else if flags & 0x40 != 0 { t[0] = f(p); t[3] = f(p + 2); p += 4; }
                else if flags & 0x80 != 0 { t = [f(p), f(p + 2), f(p + 4), f(p + 6)]; p += 8; }
                let (dx, dy) = if flags & 2 != 0 { (dx as f32, dy as f32) } else { (0.0, 0.0) };
                let n = [
                    m[0] * t[0] + m[2] * t[1], m[1] * t[0] + m[3] * t[1],
                    m[0] * t[2] + m[2] * t[3], m[1] * t[2] + m[3] * t[3],
                    m[0] * dx + m[2] * dy + m[4], m[1] * dx + m[3] * dy + m[5],
                ];
                self.outline_into(sub, n, depth + 1, out);
                if flags & 0x20 == 0 { break; }
            }
            return;
        }
        let ends: Vec<usize> = (0..nc as usize).map(|i| u16at(d, p + 2 * i)).collect();
        let Some(&last) = ends.last() else { return };
        let np = last + 1;
        p += 2 * nc as usize;
        p += 2 + u16at(d, p);
        let mut flags = Vec::with_capacity(np);
        while flags.len() < np {
            let Some(&f) = d.get(p) else { return };
            p += 1;
            flags.push(f);
            if f & 8 != 0 {
                for _ in 0..d[p] { flags.push(f); }
                p += 1;
            }
        }
        let mut coords = [vec![0i32; np], vec![0i32; np]];
        for (axis, (short, same)) in [(2u8, 16u8), (4, 32)].into_iter().enumerate() {
            let mut v = 0;
            for i in 0..np {
                let f = flags[i];
                if f & short != 0 {
                    let q = d[p] as i32;
                    p += 1;
                    v += if f & same != 0 { q } else { -q };
                } else if f & same == 0 {
                    v += i16at(d, p);
                    p += 2;
                }
                coords[axis][i] = v;
            }
        }
        let mut s = 0;
        for e in ends {
            let c: Contour = (s..(e + 1).min(np)).map(|i| {
                let (x, y) = (coords[0][i] as f32, coords[1][i] as f32);
                (m[0] * x + m[2] * y + m[4], m[1] * x + m[3] * y + m[5], flags[i] & 1 != 0)
            }).collect();
            if c.len() > 1 { out.push(c); }
            s = e + 1;
        }
    }
}
