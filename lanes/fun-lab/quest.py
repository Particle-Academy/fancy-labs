"""The `fun-lab` benchmark's Python driver.

The season of lanes/fun-lab/quest.php, played through the candidate
``fancy-fun-lab`` installed in the lab's lanes venv from its commit, on its
SQLite store, with the clock frozen where the PHP driver freezes it.

    python quest.py <job.json> <result.json>

It OBSERVES and records; it never judges. App\\Lab\\FunLab\\FunLabChecks applies
the same expectations to every runtime. A step that raises records its error
and the season goes on, so one defect cannot hide the others.
"""

from __future__ import annotations

import json
import sys
from datetime import UTC, datetime
from importlib.metadata import version
from pathlib import Path
from typing import Any

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / "python"))
from installed_commit import installed_commit  # noqa: E402
from behaviour_coverage import BehaviourCoverage  # noqa: E402

job_file, result_file = sys.argv[1], sys.argv[2]
result: dict[str, Any] = {"version": None, "reference": None, "observations": {}, "errors": [], "distributions": []}


def write() -> None:
    Path(result_file).write_text(json.dumps(result, indent=2), encoding="utf-8")


job = json.loads(Path(job_file).read_text(encoding="utf-8"))
try:
    import fancy_fun_lab
    from fancy_fun_lab import FunLab, FunLabConfig, SqliteStore, Subject

    result["version"] = version("fancy-fun-lab")
    result["reference"] = installed_commit("fancy-fun-lab")
except Exception as e:  # noqa: BLE001 - recorded, and the checks fail on it
    result["errors"].append(f"import: {type(e).__name__}: {e}")
    write()
    sys.exit(1)

now = datetime(2026, 9, 1, 10, 0, 0, tzinfo=UTC)


def at(when: datetime) -> None:
    global now
    now = when


store = SqliteStore(job["database"])
lab = FunLab(store=store, clock=lambda: now)
coverage = BehaviourCoverage(kind="judged-steps")
coverage.start()


def observe(step: str, fn: Any) -> None:
    try:
        with coverage.request():
            result["observations"][step] = fn()
    except Exception as e:  # noqa: BLE001 - recorded per step
        result["errors"].append(f"{step}: {type(e).__name__}: {e}")


kind = "quest-player"
ada, bo, cy = (Subject(kind, i) for i in (1, 2, 3))
names = {1: "ada", 2: "bo", 3: "cy"}
levels: list[dict[str, Any]] = []


def on_level(event: Any) -> None:
    levels.append({
        "metric": event.gamed_metric["slug"],
        "level": int(event.level["level"]),
        "achievements": [a["slug"] for a in getattr(event, "achievements", [])],
    })


lab.on("metric.level-reached", on_level)


def achievements_of(who: Subject) -> list[str]:
    profile = lab.find_profile(who)
    if profile is None:
        return []
    by_id = {a["id"]: a["slug"] for a in lab.achievements()}
    return sorted(by_id[g["achievement_id"]] for g in lab.achievement_grants(profile))


def catalog() -> dict[str, Any]:
    lab.setup("gamed-metric", {"slug": "combat", "name": "Combat"})
    lab.setup("gamed-metric", {"slug": "crafting", "name": "Crafting"})
    lab.setup("gamed-metric", {"slug": "stealth", "name": "Stealth"})
    for level, xp in ((1, 0), (2, 100), (3, 200), (4, 400)):
        lab.setup("metric-level", {"metric": "combat", "level": level, "xp": xp})
    lab.setup("metric-level", {"metric": "stealth", "level": 1, "xp": 50})
    lab.setup("metric-level", {"metric": "stealth", "level": 2, "xp": 80})
    lab.setup("metric-level-group", {"slug": "hero", "name": "Hero"})
    lab.setup("metric-level-group-metric", {"group": "hero", "metric": "combat", "weight": 1.0})
    lab.setup("metric-level-group-metric", {"group": "hero", "metric": "crafting", "weight": 0.5})
    lab.setup("metric-level-group-level", {"group": "hero", "level": 1, "xp": 0})
    lab.setup("metric-level-group-level", {"group": "hero", "level": 2, "xp": 254})
    lab.setup("achievement", {"slug": "adept", "name": "Adept"})
    lab.setup("achievement", {"slug": "heroic", "name": "Heroic"})
    lab.setup("prize", {"slug": "golden-ticket", "name": "Golden Ticket", "type": "physical", "inventory": 1})
    lab.attach_achievement("adept", metric_level=("combat", 3))
    lab.attach_achievement("heroic", group_level=("hero", 2))
    return {"metrics": 3, "achievements": len(lab.achievements())}


observe("catalog-setup", catalog)
observe("veteran-history", lambda: {"total_xp": int(lab.award("combat").to(ada).amount(9000).save()["total_xp"])})

at(datetime(2026, 11, 18, 12, 0, 0, tzinfo=UTC))


def crossed() -> dict[str, Any]:
    levels.clear()
    row = lab.award("combat").to(bo).amount(250).because("raid").save()
    return {"current_level": int(row["current_level"]), "levels_reached": list(levels)}


def once() -> dict[str, Any]:
    levels.clear()
    lab.award("combat").to(bo).amount(1).save()
    return {"levels_reached": list(levels), "achievements": achievements_of(bo)}


def group() -> dict[str, Any]:
    lab.award("crafting").to(bo).amount(7).save()
    info = lab.group_level_info(bo, "hero")
    return {"total_xp": int(info["total_xp"]), "current_level": int(info["current_level"]), "achievements": achievements_of(bo)}


def week() -> dict[str, Any]:
    lab.award("combat").to(ada).amount(1).save()
    lab.award("combat").to(cy).amount(100).save()
    lab.award("stealth").to(cy).amount(10).save()
    return {"ok": True}


def prize() -> dict[str, Any]:
    first = lab.grant("golden-ticket").to(bo).save()
    second = lab.grant("golden-ticket").to(cy).save()
    return {"first": first.success, "second": second.success, "second_message": second.message}


observe("levels-crossed-in-order", crossed)
observe("level-achievement-once", once)
observe("group-xp-truncated", group)
observe("play-week", week)
observe("prize-inventory", prize)


def board(entries: list[Any]) -> dict[str, Any]:
    return {
        "players": [names[int(e.profile["awardable_id"])] for e in entries],
        "period_xp": [None if e.period_xp is None else int(e.period_xp) for e in entries],
    }


observe("weekly-board-on-earned-xp", lambda: board(lab.leaderboard().for_(kind).period("weekly").get()))
observe("weekly-metric-board-on-earned-xp", lambda: board(lab.leaderboard().for_(kind).metric("combat").period("weekly").get()))


def all_time() -> dict[str, Any]:
    entries = lab.leaderboard().for_(kind).get()
    return {"players": [names[int(e.profile["awardable_id"])] for e in entries], "total_xp": [int(e.profile["total_xp"]) for e in entries]}


def floor() -> dict[str, Any]:
    i = lab.level_info(bo, "combat")
    return {"current_level": i["current_level"], "next_level_threshold": i["next_level_threshold"], "progress_percentage": i["progress_percentage"]}


def opted_out() -> dict[str, Any]:
    lab.opt_out(cy)
    return {"players": [names[int(e.profile["awardable_id"])] for e in lab.leaderboard().for_(kind).period("weekly").get()]}


def refused() -> dict[str, Any]:
    off = FunLab(store=store, clock=lambda: now, config=FunLabConfig(log_to_database=False))
    try:
        entries = off.leaderboard().for_(kind).period("weekly").get()
        return {"refused": False, "players": [names[int(e.profile["awardable_id"])] for e in entries]}
    except Exception as e:  # noqa: BLE001 - the refusal IS the observation
        return {"refused": True, "message": str(e)}


observe("all-time-board", all_time)
observe("progress-from-the-level-floor", floor)
observe("progress-never-negative", lambda: {"progress_percentage": lab.level_info(cy, "stealth")["progress_percentage"]})
observe("analytics-for-one-player", lambda: {
    "bo_points_events": lab.analytics().by_type("points").for_awardable(bo).count(),
    "all_points_events": lab.analytics().by_type("points").count(),
})
observe("opted-out-off-the-board", opted_out)
observe("period-board-refused-without-the-log", refused)
try:
    coverage.stop()
    result["coverage"] = coverage.report()
    result["distributions"] = result["coverage"]["distributions"]
except RuntimeError as error:
    result["errors"].append(str(error))
write()
