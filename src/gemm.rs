//! Matrix multiply, packed and blocked, with a small kernel per processor.
#[cfg(all(target_arch = "x86_64", target_feature = "avx2", target_feature = "fma"))]
mod kern {
    use std::arch::x86_64::*;
    pub const MR: usize = 6;
    pub const NR: usize = 16;
    #[inline(always)]
    pub unsafe fn run(k: usize, mut a: *const f32, mut b: *const f32, c: *mut f32, ldc: usize) {
        let mut r = [[_mm256_setzero_ps(); 2]; MR];
        for _ in 0..k {
            let (b0, b1) = (_mm256_loadu_ps(b), _mm256_loadu_ps(b.add(8)));
            macro_rules! row { ($i:expr) => {
                let q = _mm256_broadcast_ss(&*a.add($i));
                r[$i][0] = _mm256_fmadd_ps(q, b0, r[$i][0]);
                r[$i][1] = _mm256_fmadd_ps(q, b1, r[$i][1]);
            } }
            row!(0); row!(1); row!(2); row!(3); row!(4); row!(5);
            a = a.add(MR);
            b = b.add(NR);
        }
        for i in 0..MR { for j in 0..2 {
            let p = c.add(i * ldc + 8 * j);
            _mm256_storeu_ps(p, _mm256_add_ps(_mm256_loadu_ps(p), r[i][j]));
        } }
    }
}
#[cfg(target_arch = "aarch64")]
mod kern {
    use std::arch::aarch64::*;
    pub const MR: usize = 8;
    pub const NR: usize = 12;
    #[inline(always)]
    pub unsafe fn run(k: usize, mut a: *const f32, mut b: *const f32, c: *mut f32, ldc: usize) {
        let z = vdupq_n_f32(0.0);
        let mut r = [[z; 3]; MR];
        for _ in 0..k {
            let (b0, b1, b2) = (vld1q_f32(b), vld1q_f32(b.add(4)), vld1q_f32(b.add(8)));
            let (a0, a1) = (vld1q_f32(a), vld1q_f32(a.add(4)));
            macro_rules! row { ($i:expr, $v:expr, $l:literal) => {
                r[$i][0] = vfmaq_laneq_f32::<$l>(r[$i][0], b0, $v);
                r[$i][1] = vfmaq_laneq_f32::<$l>(r[$i][1], b1, $v);
                r[$i][2] = vfmaq_laneq_f32::<$l>(r[$i][2], b2, $v);
            } }
            row!(0, a0, 0); row!(1, a0, 1); row!(2, a0, 2); row!(3, a0, 3);
            row!(4, a1, 0); row!(5, a1, 1); row!(6, a1, 2); row!(7, a1, 3);
            a = a.add(MR);
            b = b.add(NR);
        }
        for i in 0..MR { for j in 0..3 {
            let p = c.add(i * ldc + 4 * j);
            vst1q_f32(p, vaddq_f32(vld1q_f32(p), r[i][j]));
        } }
    }
}
#[cfg(all(target_arch = "wasm32", target_feature = "simd128"))]
mod kern {
    use std::arch::wasm32::*;
    pub const MR: usize = 4;
    pub const NR: usize = 8;
    #[inline(always)]
    pub unsafe fn run(k: usize, mut a: *const f32, mut b: *const f32, c: *mut f32, ldc: usize) {
        let mut r = [[f32x4_splat(0.0); 2]; MR];
        for _ in 0..k {
            let (b0, b1) = (v128_load(b as *const v128), v128_load(b.add(4) as *const v128));
            macro_rules! row { ($i:expr) => {
                let q = v128_load32_splat(a.add($i) as *const u32);
                r[$i][0] = f32x4_add(r[$i][0], f32x4_mul(q, b0));
                r[$i][1] = f32x4_add(r[$i][1], f32x4_mul(q, b1));
            } }
            row!(0); row!(1); row!(2); row!(3);
            a = a.add(MR);
            b = b.add(NR);
        }
        for i in 0..MR { for j in 0..2 {
            let p = c.add(i * ldc + 4 * j) as *mut v128;
            v128_store(p, f32x4_add(v128_load(p), r[i][j]));
        } }
    }
}
#[cfg(not(any(
    all(target_arch = "x86_64", target_feature = "avx2", target_feature = "fma"),
    target_arch = "aarch64",
    all(target_arch = "wasm32", target_feature = "simd128")
)))]
mod kern {
    pub const MR: usize = 4;
    pub const NR: usize = 8;
    #[inline(always)]
    pub unsafe fn run(k: usize, a: *const f32, b: *const f32, c: *mut f32, ldc: usize) {
        let mut r = [[0f32; NR]; MR];
        for p in 0..k { for i in 0..MR { let q = *a.add(p * MR + i); for j in 0..NR { r[i][j] += q * *b.add(p * NR + j); } } }
        for i in 0..MR { for j in 0..NR { *c.add(i * ldc + j) += r[i][j]; } }
    }
}
use kern::{run, MR, NR};
const KC: usize = 256;
const MC: usize = 16 * MR;
const NC: usize = 64 * NR;

#[derive(Default)]
pub struct Pack { a: Vec<f32>, b: Vec<f32> }

/// A view: element (i, j) sits at i * rs + j * cs.
#[derive(Clone, Copy)]
pub struct M<'a> { pub d: &'a [f32], pub rs: usize, pub cs: usize }

/// c (row-major, row stride `rsc`) += a (m by k) times b (k by n).
pub fn gemm(m: usize, n: usize, k: usize, a: M, b: M, c: &mut [f32], rsc: usize, pk: &mut Pack) {
    if m == 0 || n == 0 || k == 0 { return; }
    assert!(a.d.len() > (m - 1) * a.rs + (k - 1) * a.cs && b.d.len() > (k - 1) * b.rs + (n - 1) * b.cs && c.len() >= (m - 1) * rsc + n);
    pk.a.resize(KC * (MC + MR), 0.0);
    pk.b.resize(KC * (NC + NR), 0.0);
    for jc in (0..n).step_by(NC) {
        let nc = NC.min(n - jc);
        for pc in (0..k).step_by(KC) {
            let kc = KC.min(k - pc);
            for j in (0..nc).step_by(NR) {
                let nr = NR.min(nc - j);
                let dst = &mut pk.b[j * kc..(j + NR) * kc];
                for p in 0..kc {
                    let src = (pc + p) * b.rs + (jc + j) * b.cs;
                    let d = &mut dst[p * NR..p * NR + NR];
                    if b.cs == 1 { d[..nr].copy_from_slice(&b.d[src..src + nr]); }
                    else { for q in 0..nr { d[q] = b.d[src + q * b.cs]; } }
                    d[nr..].fill(0.0);
                }
            }
            for ic in (0..m).step_by(MC) {
                let mc = MC.min(m - ic);
                for i in (0..mc).step_by(MR) {
                    let mr = MR.min(mc - i);
                    let dst = &mut pk.a[i * kc..(i + MR) * kc];
                    for p in 0..kc {
                        for q in 0..MR { dst[p * MR + q] = if q < mr { a.d[(ic + i + q) * a.rs + (pc + p) * a.cs] } else { 0.0 }; }
                    }
                }
                for j in (0..nc).step_by(NR) {
                    let nr = NR.min(nc - j);
                    for i in (0..mc).step_by(MR) {
                        let mr = MR.min(mc - i);
                        let (pa, pb) = (pk.a[i * kc..].as_ptr(), pk.b[j * kc..].as_ptr());
                        let at = (ic + i) * rsc + jc + j;
                        // Safe: the packed panels are full size, and partial tiles go through `t`.
                        unsafe {
                            if mr == MR && nr == NR { run(kc, pa, pb, c.as_mut_ptr().add(at), rsc); }
                            else {
                                let mut t = [0f32; MR * NR];
                                run(kc, pa, pb, t.as_mut_ptr(), NR);
                                for y in 0..mr { for x in 0..nr { c[at + y * rsc + x] += t[y * NR + x]; } }
                            }
                        }
                    }
                }
            }
        }
    }
}
