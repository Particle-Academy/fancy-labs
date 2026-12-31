//! What the pages say: invented documents for testing, random lines for training.
use crate::rng::Rng;

/// Class 0 is the CTC blank; class i is the i-th character here (counted from 1).
pub const CHARS: &str = " !\"#$%&'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~£€¥§°²©®½×–—‘’“”…•àáâäãåæçèéêëìíîïñòóôöõøùúûüÿßœÀÁÂÄÅÆÇÈÉÊËÍÎÑÓÔÖØÙÚÜŒ¿¡«»";
pub fn classes() -> usize { CHARS.chars().count() + 1 }

pub struct Corpus {
    pub prose: Vec<&'static str>,
    pub small: Vec<&'static str>,
    pub heads: Vec<&'static str>,
    pub items: Vec<&'static str>,
    pub names: Vec<&'static str>,
    pub streets: Vec<&'static str>,
    pub towns: Vec<&'static str>,
}
macro_rules! corpus { ($p:literal) => { Corpus {
    prose: lines(include_str!(concat!("../text/", $p, "-prose.txt"))), small: lines(include_str!(concat!("../text/", $p, "-small.txt"))),
    heads: lines(include_str!(concat!("../text/", $p, "-heads.txt"))), items: lines(include_str!(concat!("../text/", $p, "-items.txt"))),
    names: lines(include_str!(concat!("../text/", $p, "-names.txt"))), streets: lines(include_str!(concat!("../text/", $p, "-streets.txt"))),
    towns: lines(include_str!(concat!("../text/", $p, "-towns.txt"))),
} } }
fn lines(s: &'static str) -> Vec<&'static str> { s.lines().filter(|l| !l.is_empty()).collect() }
pub fn test_corpus() -> Corpus { corpus!("test") }
pub fn val_corpus() -> Corpus { corpus!("val") }

pub struct Words { common: Vec<&'static str>, dict: Vec<String> }
impl Words {
    /// `dict`: contents of a word list found on the machine, if there is one.
    pub fn new(dict: &str) -> Words {
        Words {
            common: include_str!("../text/common-words.txt").split_whitespace().collect(),
            dict: dict.split_whitespace().filter(|w| w.len() < 13 && w.is_ascii()).map(String::from).collect(),
        }
    }
    fn invented(&self, r: &mut Rng) -> String {
        const ON: &[&str] = &["b", "br", "c", "ch", "d", "f", "fl", "g", "gr", "h", "j", "k", "l", "m", "n", "p", "pl", "qu", "r", "s", "sh", "st", "t", "th", "tr", "v", "w", "wh", "x", "y", "z", "", ""];
        const V: &[&str] = &["a", "e", "i", "o", "u", "ea", "ee", "ou", "ai", "io", "e", "a", "i"];
        const C: &[&str] = &["", "", "n", "r", "s", "t", "l", "ll", "ck", "ng", "m", "d", "p", "ff", "tt", "ss", "x", "rn", "nt", "w", "y", "g", "b", "k", "f", "v", "ffi", "fl", "fi"];
        let mut s = String::new();
        for _ in 0..r.int(1, 3) { s += r.pick(ON); s += r.pick(V); s += r.pick(C); }
        s
    }
    fn word(&self, r: &mut Rng) -> String {
        let q = r.f();
        let mut w = if q < 0.45 { r.pick(&self.common).to_string() } else if q < 0.75 && !self.dict.is_empty() { r.pick(&self.dict).clone() } else { self.invented(r) };
        if r.chance(0.12) { w += r.pick(&["s", "ed", "ing", "’s", "'s", "er", "ly", "n’t"]); }
        w
    }
    fn number(&self, r: &mut Rng) -> String {
        let d = |r: &mut Rng, n: usize| (0..n).map(|_| char::from(b'0' + r.below(10) as u8)).collect::<String>();
        let k = r.int(1, 4);
        match r.below(16) {
            0 | 1 => { let n = d(r, k); format!("{}{}.{}", r.pick(&["£", "$", "€", "", "", "¥"]), n, d(r, 2)) }
            2 => format!("{}{},{}.{}", r.pick(&["£", "$", "€", ""]), r.int(1, 99), d(r, 3), d(r, 2)),
            3 => format!("{}%", r.int(0, 100)),
            4 => format!("{}.{}%", r.int(0, 40), d(r, 1)),
            5 => format!("{:02}/{:02}/{}", r.int(1, 31), r.int(1, 12), r.int(1980, 2039)),
            6 => format!("{}-{:02}-{:02}", r.int(1980, 2039), r.int(1, 12), r.int(1, 31)),
            7 => format!("{:02}:{:02}", r.int(0, 23), r.int(0, 59)),
            8 => format!("({}) {}-{}", d(r, 3), d(r, 3), d(r, 4)),
            9 => { let a = char::from(b'A' + r.below(26) as u8); let b = char::from(b'A' + r.below(26) as u8); format!("{a}{b}{}-{}", r.pick(&["", "-"]), d(r, k + 1)) }
            10 => format!("{} {}", r.int(1, 900), r.pick(&["mm", "cm", "m", "kg", "g", "ml", "l", "km", "°C", "V", "Hz", "A", "x", "m²"])),
            11 => format!("#{}", d(r, k + 1)),
            12 => format!("{}({})", r.int(1, 30), r.pick(&["a", "b", "c", "i", "ii", "1", "2"])),
            13 => { let mut s = String::new(); for _ in 0..r.int(3, 8) { s.push(*r.pick(b"ABCDEFGHJKLMNPQRSTUVWXYZ0123456789") as char); } s }
            _ => d(r, k + 1),
        }
    }
    /// One line of text for training, at most about `max` characters.
    pub fn line(&self, r: &mut Rng, max: usize) -> String {
        let all: Vec<char> = CHARS.chars().collect();
        let mut s = String::new();
        let kind = r.f();
        let upper = r.chance(0.07);
        let title = r.chance(0.1);
        let accents = r.chance(0.12);
        let mut cap = r.chance(0.5);
        let target = r.int(3.min(max), max);
        while s.chars().count() < target {
            let mut w = if kind < 0.68 { if r.chance(0.1) { self.number(r) } else { self.word(r) } }
                else if kind < 0.85 { if r.chance(0.7) { self.number(r) } else { self.word(r) } }
                else { (0..r.int(1, 8)).map(|_| *r.pick(&all[1..])).collect() };
            if cap || title || r.chance(0.06) {
                let mut c = w.chars();
                if let Some(f) = c.next() { w = f.to_uppercase().chain(c).collect(); }
            }
            if upper { w = w.to_uppercase(); }
            if accents { w = w.chars().map(|c| accent(c, r)).collect(); }
            cap = false;
            let q = r.f();
            if q < 0.07 { w += ","; }
            else if q < 0.12 { w += "."; cap = true; }
            else if q < 0.13 { w += ";"; }
            else if q < 0.145 { w += ":"; }
            else if q < 0.155 { w += r.pick(&["!", "?", "…", "*"]); cap = true; }
            else if q < 0.175 { w = format!("({w})"); }
            else if q < 0.195 { w = format!("“{w}”"); }
            else if q < 0.21 { w = format!("\"{w}\""); }
            else if q < 0.22 { w = format!("‘{w}’"); }
            else if q < 0.235 { w += r.pick(&[" –", " —", " -", " &", " /", " •", " ="]); }
            else if q < 0.25 { w = format!("{w}{}{}", r.pick(&["-", "-", "-", "/", "–", "@", "_", "."]), self.word(r)); }
            if !s.is_empty() { s.push(' '); }
            s += &w;
        }
        let ok: String = s.chars().filter(|c| CHARS.contains(*c)).collect();
        ok.split_whitespace().collect::<Vec<_>>().join(" ")
    }
}
fn accent(c: char, r: &mut Rng) -> char {
    if !r.chance(0.3) { return c; }
    let set: &[char] = match c {
        'a' => &['à', 'á', 'â', 'ä', 'ã', 'å', 'æ'], 'c' => &['ç'], 'e' => &['è', 'é', 'ê', 'ë', 'é'], 'i' => &['ì', 'í', 'î', 'ï'], 'n' => &['ñ'],
        'o' => &['ò', 'ó', 'ô', 'ö', 'õ', 'ø', 'œ'], 'u' => &['ù', 'ú', 'û', 'ü'], 'y' => &['ÿ'], 's' => &['ß'],
        'A' => &['À', 'Á', 'Â', 'Ä', 'Å', 'Æ'], 'C' => &['Ç'], 'E' => &['È', 'É', 'Ê', 'Ë'], 'I' => &['Í', 'Î'], 'N' => &['Ñ'],
        'O' => &['Ó', 'Ô', 'Ö', 'Ø', 'Œ'], 'U' => &['Ù', 'Ú', 'Ü'], _ => return c,
    };
    *r.pick(set)
}
