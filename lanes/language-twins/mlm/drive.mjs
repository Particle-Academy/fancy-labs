// The mlm family through @particle-academy/fancy-mlm. Twin of drive.php and drive.py.
export default async function (load, job) {
  const { amountAsInt, ArrayAttributionStore, ArrayMemberRepository, AttributionError, CollectingRewardSink, CompensationPlan, InvalidInput, policyFrom, ReferralEngine, ReferralProgram, scopeKey, SessionHasher } =
    await load(job.package);

  const at = (time) => (time === undefined ? null : new Date(time));
  const error = (e) => {
    if (e instanceof InvalidInput) return `InvalidInput ${e.field}`;
    if (e instanceof AttributionError) return e.name;
    return e instanceof RangeError ? 'does not fit' : null;
  };
  const distribute = ({ plan, members, origin, amount }) => {
    const sink = new CollectingRewardSink();
    const rewards = new ReferralEngine(CompensationPlan.fromJSON(plan), new ArrayMemberRepository(members), sink).distribute(origin, amount);
    return [rewards, sink.paid];
  };

  const programme = async ({ policy, clock, authorize, members, codes }) => {
    const store = new ArrayAttributionStore();
    for (const member of members) store.addMember(...member);
    for (const { code, member, scope, expiresAt } of codes) {
      await store.saveCode({ code, memberId: member, scope: scopeKey(scope), status: 'active', expiresAt: at(expiresAt), createdAt: null });
    }
    const program = new ReferralProgram(store, new SessionHasher('a long random secret'), policyFrom(policy), clock && (() => at(clock)), undefined, authorize === undefined ? undefined : () => authorize);
    return {
      scan: async (s) => (await program.recordScan(s.code, s.visitor, {}, at(s.at))).status,
      signup: async (s) => {
        const { attributed, reason, sponsorMemberId, code, scope } = await program.attributeSignup(s.member, s.visitor, at(s.at));
        return { attributed, reason, sponsor: sponsorMemberId, code, scope };
      },
      revoke: (s) => program.revokeCode(s.code),
      assign: async (s) => (await program.assignSponsor(s.member, s.sponsor)) ?? null,
      sponsor: (s) => store.sponsorOf(s.member),
      correct: async (s) => {
        const c = await program.correctSponsor(s.member, s.to, s.reason, s.actor);
        return { member: c.memberId, from: c.fromSponsorId, to: c.toSponsorId, reason: c.reason, actor: c.actorId, at: c.correctedAt.getTime() / 1000 };
      },
      corrections: async (s) => (await program.sponsorCorrections(s.member)).length,
      prune: (s) => program.pruneScans(s.retention, at(s.now)),
      stats: async (s) =>
        (await program.stats(s.by, at(s.from), at(s.to), s.filter)).map((r) => ({ key: r.key, scans: r.scans, sessions: r.uniqueSessions, signups: r.signups, rate: r.conversionRate })),
    };
  };

  return {
    ops: {
      pay(args) {
        const [rewards, paid] = distribute(args);
        return {
          rewards: rewards.map((r) => ({ recipient: r.recipientMemberId, level: r.level, base: r.baseAmount, factor: r.levelFactor, tier: r.tier, multiplier: r.tierMultiplier, amount: r.amount })),
          paid: JSON.stringify(paid) === JSON.stringify(rewards) ? paid.length : 'not what was returned',
        };
      },
      'pay-whole': (args) => distribute(args)[0].map(amountAsInt),
      whole: ({ amounts }) => amounts.map((amount) => amountAsInt({ originMemberId: 'a', recipientMemberId: 'b', level: 1, metric: 'm', baseAmount: amount, tier: 'default', tierMultiplier: 1, levelFactor: 1, amount, context: {} })),
      async programme({ steps, ...args }) {
        const take = await programme(args);
        const answers = [];
        for (const step of steps) {
          try {
            answers.push(await take[step.do](step));
          } catch (e) {
            const name = error(e);
            if (name === null) throw e;
            answers.push({ error: name });
          }
        }
        return answers;
      },
      async issue({ count, scope }) {
        const program = new ReferralProgram(new ArrayAttributionStore().addMember('1'), new SessionHasher('a long random secret'));
        const codes = [];
        for (let i = 0; i < count; i++) codes.push(await program.issueCode('1', scope));
        const of = (key) => [...new Set(codes.map((c) => c[key]))];
        return { unique: of('code').length, shape: of('code').every((c) => /^[0-9a-hjkmnp-tv-z]{16}$/.test(c)), scopes: of('scope'), status: of('status') };
      },
      hash: ({ key, session }) => new SessionHasher(key).hash(session),
    },
    error,
  };
}
