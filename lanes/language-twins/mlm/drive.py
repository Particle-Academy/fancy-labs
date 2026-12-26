"""The mlm family through the fancy-mlm Python package. Twin of drive.php and drive.mjs."""

import re
from datetime import datetime

from fancy_mlm import (
    ArrayAttributionStore,
    ArrayMemberRepository,
    AttributionError,
    AttributionPolicy,
    CollectingRewardSink,
    CompensationPlan,
    InvalidInput,
    Member,
    ReferralCode,
    ReferralEngine,
    ReferralProgram,
    RewardComputation,
    SessionHasher,
    amount_as_int,
    scope_key,
)

FIELDS = {"id": "id", "sponsorId": "sponsor_id", "tier": "tier", "active": "active", "placementId": "placement_id"}


def error(problem):
    if isinstance(problem, InvalidInput):
        return f"InvalidInput {problem.field}"
    if isinstance(problem, AttributionError):
        return type(problem).__name__
    return "does not fit" if isinstance(problem, ValueError) else None


def at(time):
    return None if time is None else datetime.fromisoformat(time)


def distribute(args):
    members = [Member(**{FIELDS[key]: value for key, value in member.items()}) for member in args["members"]]
    sink = CollectingRewardSink()
    engine = ReferralEngine(CompensationPlan.from_array(args["plan"]), ArrayMemberRepository(members), sink)
    return engine.distribute(args["origin"], args["amount"]), sink.paid


def pay(args):
    rewards, paid = distribute(args)
    rows = [
        {"recipient": r.recipient_member_id, "level": r.level, "base": r.base_amount, "factor": r.level_factor,
         "tier": r.tier, "multiplier": r.tier_multiplier, "amount": r.amount}
        for r in rewards
    ]  # fmt: skip
    return {"rewards": rows, "paid": len(paid) if list(paid) == list(rewards) else "not what was returned"}


def programme(args):
    store = ArrayAttributionStore()
    for member in args["members"]:
        store.add_member(*member)
    for code in args["codes"]:
        store.save_code(ReferralCode(code["code"], code["member"], scope_key(code["scope"]), expires_at=at(code.get("expiresAt"))))
    options = {}
    if "clock" in args:
        options["clock"] = lambda: at(args["clock"])
    if "authorize" in args:
        options["authorize_correction"] = lambda request: args["authorize"]
    program = ReferralProgram(store, SessionHasher("a long random secret"), AttributionPolicy.from_array(args["policy"]), **options)

    def signup(s):
        d = program.attribute_signup(s["member"], s["visitor"], at(s["at"]))
        return {"attributed": d.attributed, "reason": d.reason, "sponsor": d.sponsor_member_id, "code": d.code, "scope": d.scope}

    def correct(s):
        c = program.correct_sponsor(s["member"], s["to"], s["reason"], s["actor"])
        return {"member": c.member_id, "from": c.from_sponsor_id, "to": c.to_sponsor_id, "reason": c.reason, "actor": c.actor_id, "at": c.corrected_at.timestamp()}

    def stats(s):
        rows = program.stats(s["by"], at(s["from"]), at(s["to"]), s.get("filter"))
        return [{"key": r.key, "scans": r.scans, "sessions": r.unique_sessions, "signups": r.signups, "rate": r.conversion_rate} for r in rows]

    take = {
        "scan": lambda s: program.record_scan(s["code"], s["visitor"], {}, at(s["at"])).status,
        "signup": signup,
        "revoke": lambda s: program.revoke_code(s["code"]),
        "assign": lambda s: program.assign_sponsor(s["member"], s["sponsor"]),
        "sponsor": lambda s: store.sponsor_of(s["member"]),
        "correct": correct,
        "corrections": lambda s: len(program.sponsor_corrections(s["member"])),
        "prune": lambda s: program.prune_scans(s["retention"], at(s["now"])),
        "stats": stats,
    }
    answers = []
    for step in args["steps"]:
        try:
            answers.append(take[step["do"]](step))
        except Exception as problem:
            if error(problem) is None:
                raise
            answers.append({"error": error(problem)})
    return answers


def issue(args):
    program = ReferralProgram(ArrayAttributionStore().add_member("1"), SessionHasher("a long random secret"))
    codes = [program.issue_code("1", tuple(args["scope"])) for _ in range(args["count"])]
    return {
        "unique": len({c.code for c in codes}),
        "shape": all(re.fullmatch("[0-9a-hjkmnp-tv-z]{16}", c.code) for c in codes),
        "scopes": sorted({c.scope for c in codes}),
        "status": sorted({c.status for c in codes}),
    }


def driver(job):
    ops = {
        "pay": pay,
        "pay-whole": lambda args: [amount_as_int(r) for r in distribute(args)[0]],
        "whole": lambda args: [amount_as_int(RewardComputation("a", "b", 1, "m", amount, "default", 1.0, 1.0, amount)) for amount in args["amounts"]],
        "programme": programme,
        "issue": issue,
        "hash": lambda args: SessionHasher(args["key"]).hash(args["session"]),
    }
    return ops, error
