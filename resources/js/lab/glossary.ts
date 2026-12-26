/**
 * Plain-English definitions for the lab's judging vocabulary, shown as
 * tooltips wherever the word appears (owner, 2026-11-15: replace or explain
 * codes like C6, G9, "A/B arm v2", "kappa" and "Krippendorff alpha").
 *
 * The visible text uses the short plain label; the definition, with the
 * technical name in it, is one hover away.
 */
export const GLOSSARY = {
    calibration:
        'A test of the judges themselves: they score websites whose quality is already known (clean sites, and copies with a flaw planted on purpose), so the lab can see whether any single cheaper judge is reliable enough to trust.',
    referencePanel:
        'The full panel of AI judges whose combined score the lab trusts today. It is the expensive way to score; a single cheaper judge replaces it for a quality only by matching it.',
    agreement:
        "How often this judge gives the same score as the reference panel, after allowing for agreement that would happen by chance. Statistically this is Cohen's kappa: 1 is perfect, 0 is no better than chance.",
    panelAgreement:
        "How much the reference judges agree with each other. Statistically this is Krippendorff's alpha: 1 is perfect, 0 is no better than chance. Below 0.667 the panel is too unsure of itself for its score to count.",
    exactMatch: 'The share of scores where this judge gave exactly the panel\'s score, and the share within one step of it. Unlike agreement, this does not allow for chance.',
    detection: 'Of the sites with a flaw planted on purpose, the share where this judge lowered its score, i.e. noticed the flaw.',
    falseDrops: 'Of the clean sites, the share where this judge lowered its score anyway: a false alarm. Lower is better.',
    repeatSd: 'How much this judge\'s score moves when it scores the same site again (the standard deviation across repeats). Lower is steadier.',
    instructions:
        'Which version of the scoring instructions this calibration tested. The lab sometimes runs two versions side by side (an "A/B" test, each version an "arm") to see which makes the judges more reliable.',
    familyRule:
        'Which judges count as independent of each other. Judges from the same model family tend to make the same mistakes, so the panel needs judges from different families. Until a second AI provider exists, the owner ruled that Haiku, Sonnet and Opus count as separate judges.',
    approval: 'Paid runs need the owner\'s approval first, with a spending cap. These are the ids of that question and of his answer.',
    scoringPoint: 'One website, frozen as it was, that the judges are asked to score: a built site, a clean reference site, or a copy with a flaw planted on purpose.',
    gate: 'An automatic pass-or-fail check run by code, not by a judge: broken links, accessibility, valid HTML and so on.',
    criterion: 'A quality the AI judges score on a five-step scale, such as the quality of the copy or the visual layout.',
    plantedFlaw: 'A copy of a clean site with one flaw added on purpose, so the lab can check that the judges and the automatic checks notice it.',
} as const;

export type GlossaryKey = keyof typeof GLOSSARY;

/** The definition for a criterion or gate code, with the code kept visible in it. */
export function codeDefinition(code: string, name: string | undefined): string {
    if (code.startsWith('G')) {
        return `${name ?? code} (check ${code}). ${GLOSSARY.gate}`;
    }

    return `${name ?? code} (quality ${code}). ${GLOSSARY.criterion}`;
}
