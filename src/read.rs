//! Page in, text out; and the same thing for WebAssembly.
use crate::nn::{greedy, Net, Work, T};
use crate::page::{read_layout, LINE_H};
use crate::raster::Img;
use crate::text::CHARS;

pub struct Reader { pub net: Net, chars: Vec<char> }
impl Reader {
    pub fn new(net: Net) -> Reader { Reader { net, chars: CHARS.chars().collect() } }
    pub fn line(&self, crop: &[f32], cw: usize, wk: &mut Work) -> (String, f32) {
        // Paper on both sides, as in training; with 4 columns the last full stop of a line was often lost.
        let pad = 24;
        let w = cw.div_ceil(4) * 4 + 2 * pad;
        let mut x = T::new(1, LINE_H, w);
        for y in 0..LINE_H { x.d[y * w + pad..y * w + pad + cw].copy_from_slice(&crop[y * cw..(y + 1) * cw]); }
        let l = self.net.forward(x, wk, None);
        let (ids, conf) = greedy(&l, 0, l.w);
        (ids.iter().map(|&i| self.chars[i as usize - 1]).collect(), conf)
    }
    pub fn page(&self, img: &Img) -> String {
        let mut wk = Work::default();
        let mut out = String::new();
        for row in read_layout(img) {
            let mut parts = vec![];
            for s in &row.segs {
                let (t, conf) = self.line(&s.crop, s.cw, &mut wk);
                let t = t.trim().to_string();
                #[cfg(not(target_arch = "wasm32"))]
                if std::env::var_os("OCR_SHOW").is_some() { eprintln!("{conf:.3} {}x{} {t}", s.x0, row.top); }
                // Dirt, signatures and broken stamps read with little certainty; the limits come from the tuning pages.
                if t.is_empty() || conf < 0.7 || (t.chars().count() < 5 && conf < 0.85) { continue; }
                parts.push(t);
            }
            if !parts.is_empty() { out += &parts.join(" "); out.push('\n'); }
        }
        out
    }
}

#[cfg(target_arch = "wasm32")]
mod wasm {
    use super::*;
    use crate::nn::load_q8;
    static mut READER: Option<Reader> = None;
    static mut TEXT: String = String::new();
    #[no_mangle]
    pub extern "C" fn reserve(n: usize) -> *mut u8 {
        let mut v = Vec::<u8>::with_capacity(n);
        let p = v.as_mut_ptr();
        std::mem::forget(v);
        p
    }
    /// # Safety: `p` came from `reserve(n)` and was filled by the caller.
    #[no_mangle]
    pub unsafe extern "C" fn model(p: *mut u8, n: usize) -> bool {
        let d = Vec::from_raw_parts(p, n, n);
        let r = load_q8(&d).map(Reader::new);
        let ok = r.is_some();
        *(&raw mut READER) = r;
        ok
    }
    /// # Safety: `p` came from `reserve(w * h)`; one grey byte per pixel. Returns the length of the text.
    #[no_mangle]
    pub unsafe extern "C" fn read(p: *mut u8, w: usize, h: usize) -> usize {
        let d = Vec::from_raw_parts(p, w * h, w * h);
        let img = Img::from_u8(w, h, &d);
        drop(d);
        let t = &mut *(&raw mut TEXT);
        *t = match &*(&raw const READER) { Some(r) => r.page(&img), None => String::new() };
        t.len()
    }
    #[no_mangle]
    pub unsafe extern "C" fn text() -> *const u8 { (*(&raw const TEXT)).as_ptr() }
}
