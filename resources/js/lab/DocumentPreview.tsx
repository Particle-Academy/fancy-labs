import { FileViewer } from '@particle-academy/fancy-code';
import { Callout } from '@particle-academy/react-fancy';
import './officeViewers';

/**
 * The document the agent produced, rendered with the kit's OWN viewers.
 *
 * ## Why this is the ecosystem test and a download link is not
 *
 * The lab used to hand you a file and ask you to open it somewhere else. That
 * tests one package. What ships is a chain:
 *
 *     holy-sheet writes .xlsx  ->  holy-sheet reads it  ->  <SheetWorkbook>
 *     dark-slide writes .pptx  ->  dark-slide reads it  ->  <SlideViewer>
 *     last-word  writes .docx  ->  last-word  reads it  ->  rendered blocks
 *
 * Every link is first-party, and until now the lab exercised only the first.
 * A reader could have been entirely broken and every brief would still have
 * reported clean, because nothing ever asked one to open the file.
 *
 * ## What a failure here means
 *
 * The schema shown is what our READER recovered, never what the agent
 * submitted. So a document that renders thin here while the evidence says it
 * was rich is not a viewer bug — it is a writer and reader that disagree, which
 * is the most valuable thing this panel can find.
 */

type Props = {
    kind: string;
    readBack: Record<string, unknown> | null;
    readBackError: string | null;
};

export function DocumentPreview({ kind, readBack, readBackError }: Props) {
    if (readBackError !== null) {
        // A document our own reader cannot open is a BROKEN PAIR, and saying so
        // is more useful than hiding the panel. This is the finding the lab
        // could not previously reach.
        return (
            // The heading is a child, not `title`: `Callout` has no title slot, so
            // a `title` prop only ever became a hover tooltip and the heading
            // never rendered.
            <Callout color="red">
                <div className="font-semibold">Our own reader could not open this document</div>
                {readBackError}
                <div className="mt-1 text-xs opacity-80">
                    The writer produced a file the matching reader rejects. That is a defect in the
                    pair regardless of how the brief scored.
                </div>
            </Callout>
        );
    }

    if (readBack === null) {
        return null;
    }

    if (kind === 'workbook' || kind === 'deck' || kind === 'document') {
        // Through FileViewer and the kit's registered viewers (officeViewers.ts),
        // as any consumer opens a file: the framed SheetWorkbook / SlideViewer,
        // fed the document our reader recovered. dark-slide's deck schema
        // mirrors fancy-slides' types, and fancy-sheets maps holy-sheet's; if
        // either ever needs a mapping layer here, the pair has drifted.
        return (
            <div className="h-[28rem]">
                <FileViewer
                    fileKind={{ kind: 'office', officeKind: kind === 'deck' ? 'pptx' : kind === 'workbook' ? 'xlsx' : 'docx' }}
                    document={readBack}
                    style={{ height: '100%' }}
                />
            </div>
        );
    }

    return null;
}
