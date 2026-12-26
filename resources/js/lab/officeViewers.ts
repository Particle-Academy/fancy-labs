import { PptxReader } from '@particle-academy/dark-slide';
import { registerOfficeViewer } from '@particle-academy/fancy-code';
import { DocFileView } from '@particle-academy/fancy-docs';
import { WorkbookFileView } from '@particle-academy/fancy-sheets';
import { DeckFileView } from '@particle-academy/fancy-slides';
import { XlsxReader } from '@particle-academy/holy-sheet';
import { DocxReader } from '@particle-academy/last-word';

/**
 * The lab opens decks, workbooks and documents the way any consumer does: through
 * fancy-code's FileViewer with the kit's registered viewers, not its own
 * wiring. It always has the server-read document (PHP readers), which the
 * viewer prefers; the browser readers are there for a file with only a URL.
 */
registerOfficeViewer('pptx', DeckFileView, { read: (bytes) => new PptxReader().read(bytes) });
registerOfficeViewer('xlsx', WorkbookFileView, { read: (bytes) => new XlsxReader().describe(bytes) });
registerOfficeViewer('docx', DocFileView, { read: (bytes) => new DocxReader().read(bytes) });
