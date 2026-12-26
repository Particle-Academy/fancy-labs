// The `fun-lab` benchmark's Node driver: the season of lanes/fun-lab/quest.php,
// played through the candidate @particle-academy/fancy-fun-lab (installed in the
// benchmark's own fixture, App\Lab\FunLab\FunLabFixture), on its SQLite store,
// with the clock frozen where the PHP driver freezes it.
//
//   node quest.mjs <job.json> <result.json>
//
// It OBSERVES and records; it never judges. App\Lab\FunLab\FunLabChecks applies
// the same expectations to every runtime. A step that throws records its error
// and the season goes on, so one defect cannot hide the others.

import { readFileSync, writeFileSync } from "node:fs";
import { createRequire } from "node:module";
import { join } from "node:path";
import { pathToFileURL } from "node:url";

const [jobFile, resultFile] = process.argv.slice(2);
const result = { version: null, reference: null, observations: {}, errors: [] };
process.on("exit", () => writeFileSync(resultFile, JSON.stringify(result, null, 2)));

const job = JSON.parse(readFileSync(jobFile, "utf8"));
const name = "@particle-academy/fancy-fun-lab";
const manifest = JSON.parse(readFileSync(join(job.fixture_dir, "node_modules", ...name.split("/"), "package.json"), "utf8"));
result.version = manifest.version;
// The tarball carries no commit; the lab packed it from this one and the
// fixture's read-back proved the installed integrity is that pack's.
result.reference = job.commit;

const require = createRequire(join(job.fixture_dir, "package.json"));
const { FunLab } = await import(pathToFileURL(require.resolve(name)).href);
const { SqliteStore } = await import(pathToFileURL(require.resolve(`${name}/sqlite`)).href);

let now = new Date("2026-09-01T10:00:00Z");
const at = (when) => {
  now = new Date(when);
};
const store = new SqliteStore(job.database);
const lab = new FunLab({ store, clock: () => now });

const observe = (step, fn) => {
  try {
    result.observations[step] = fn();
  } catch (e) {
    result.errors.push(`${step}: ${e?.name ?? "Error"}: ${e?.message ?? e}`);
  }
};

// Players: the same three as the PHP season, ids 1 to 3 in the same order.
const type = "quest-player";
const [ada, bo, cy] = [1, 2, 3].map((id) => ({ type, id }));
const names = { 1: "ada", 2: "bo", 3: "cy" };
// Each observation takes a COPY: the listener keeps pushing into `levels`, and
// an observation holding the live array would later gain levels other players
// crossed (it did: cy's level 2 in play-week appeared under bo's step).
let levels = [];
lab.on("metric.level-reached", (e) => {
  levels.push({ metric: e.metric.slug, level: Number(e.level.level), achievements: e.achievements.map((a) => a.slug) });
});
const achievementsOf = (who) => lab.achievementGrantResources(who).map((g) => g.achievement_slug).sort();

observe("catalog-setup", () => {
  lab.setup("gamed-metric", { slug: "combat", name: "Combat" });
  lab.setup("gamed-metric", { slug: "crafting", name: "Crafting" });
  lab.setup("gamed-metric", { slug: "stealth", name: "Stealth" });
  for (const [level, xp] of [[1, 0], [2, 100], [3, 200], [4, 400]]) lab.setup("metric-level", { metric: "combat", level, xp });
  lab.setup("metric-level", { metric: "stealth", level: 1, xp: 50 });
  lab.setup("metric-level", { metric: "stealth", level: 2, xp: 80 });
  lab.setup("metric-level-group", { slug: "hero", name: "Hero" });
  lab.setup("metric-level-group-metric", { group: "hero", metric: "combat", weight: 1.0 });
  lab.setup("metric-level-group-metric", { group: "hero", metric: "crafting", weight: 0.5 });
  lab.setup("metric-level-group-level", { group: "hero", level: 1, xp: 0 });
  lab.setup("metric-level-group-level", { group: "hero", level: 2, xp: 254 });
  lab.setup("achievement", { slug: "adept", name: "Adept" });
  lab.setup("achievement", { slug: "heroic", name: "Heroic" });
  lab.setup("prize", { slug: "golden-ticket", name: "Golden Ticket", type: "physical", inventory: 1 });
  lab.attachAchievement("adept", { metric: "combat", level: 3 });
  lab.attachAchievement("heroic", { group: "hero", level: 2 });
  return { metrics: 3, achievements: lab.catalogResources().achievements.length };
});

observe("veteran-history", () => ({ total_xp: Number(lab.award("combat").to(ada).amount(9000).save().total_xp) }));

at("2026-11-18T12:00:00Z");
observe("levels-crossed-in-order", () => {
  levels = [];
  const row = lab.award("combat").to(bo).amount(250).because("raid").save();
  return { current_level: Number(row.current_level), levels_reached: [...levels] };
});
observe("level-achievement-once", () => {
  levels = [];
  lab.award("combat").to(bo).amount(1).save();
  return { levels_reached: [...levels], achievements: achievementsOf(bo) };
});
observe("group-xp-truncated", () => {
  lab.award("crafting").to(bo).amount(7).save();
  const info = lab.levelInfo(bo, { group: "hero" });
  return { total_xp: info.total_xp, current_level: info.current_level, achievements: achievementsOf(bo) };
});
observe("play-week", () => {
  lab.award("combat").to(ada).amount(1).save();
  lab.award("combat").to(cy).amount(100).save();
  lab.award("stealth").to(cy).amount(10).save();
  return { ok: true };
});
observe("prize-inventory", () => {
  const first = lab.grant("golden-ticket").to(bo).save();
  const second = lab.grant("golden-ticket").to(cy).save();
  return { first: first.success, second: second.success, second_message: second.message };
});

const rowsOf = (b) => (Array.isArray(b) ? b : (b.entries ?? b.items ?? []));
const board = (b) => {
  const rows = rowsOf(b);
  return { players: rows.map((r) => names[r.awardable_id]), period_xp: rows.map((r) => (r.period_xp == null ? null : Number(r.period_xp))) };
};
observe("weekly-board-on-earned-xp", () => board(lab.leaderboard().for(type).period("weekly").get()));
observe("weekly-metric-board-on-earned-xp", () => board(lab.leaderboard().for(type).metric("combat").period("weekly").get()));
observe("all-time-board", () => {
  const rows = rowsOf(lab.leaderboard().for(type).get());
  return { players: rows.map((r) => names[r.awardable_id]), total_xp: rows.map((r) => Number(r.total_xp)) };
});
observe("progress-from-the-level-floor", () => {
  const i = lab.levelInfo(bo, { metric: "combat" });
  return { current_level: i.current_level, next_level_threshold: i.next_level_threshold, progress_percentage: i.progress_percentage };
});
observe("progress-never-negative", () => ({ progress_percentage: lab.levelInfo(cy, { metric: "stealth" }).progress_percentage }));
observe("analytics-for-one-player", () => ({
  bo_points_events: lab.analytics().byType("points").forAwardable(bo).count(),
  all_points_events: lab.analytics().byType("points").count(),
}));
observe("opted-out-off-the-board", () => {
  lab.optOut(cy);
  return { players: rowsOf(lab.leaderboard().for(type).period("weekly").get()).map((r) => names[r.awardable_id]) };
});
observe("period-board-refused-without-the-log", () => {
  // The same store, with the event log turned off, as a host would configure it.
  const off = new FunLab({ store, clock: () => now, config: { logToDatabase: false } });
  try {
    const rows = rowsOf(off.leaderboard().for(type).period("weekly").get());
    return { refused: false, players: rows.map((r) => names[r.awardable_id]) };
  } catch (e) {
    return { refused: true, message: String(e?.message ?? e) };
  }
});
