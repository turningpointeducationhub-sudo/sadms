import PDFDocument from 'pdfkit';

/**
 * Shared PDF primitives.
 *
 * pdfkit is a drawing API, not a layout engine — it has no concept of a table,
 * a page break inside one, or a repeated header. Those are built here once so
 * the three document types (invoice, purchase order, delivery challan) share
 * identical geometry and a 40-line order does not silently run off the page.
 */

export const PAGE = {
  width: 595.28,   // A4 portrait, points
  height: 841.89,
  margin: 36,
} as const;

export const CONTENT_WIDTH = PAGE.width - PAGE.margin * 2;

const COLOURS = {
  ink: '#1c2733',
  muted: '#5c6b7a',
  faint: '#8794a1',
  rule: '#c3ccd6',
  band: '#eef3f7',
  brand: '#1e5f8e',
} as const;

export type Doc = PDFKit.PDFDocument;

export interface Column {
  header: string;
  width: number;
  align?: 'left' | 'right' | 'center';
  /** Rendered value for a row. */
  value: (row: Record<string, unknown>, index: number) => string;
}

export function createDocument(title: string, subject: string): Doc {
  return new PDFDocument({
    size: 'A4',
    margin: PAGE.margin,
    bufferPages: true,
    info: { Title: title, Subject: subject, Producer: 'Distribution SFA', Creator: 'Distribution SFA' },
  });
}

export function rule(doc: Doc, y?: number, colour: string = COLOURS.rule): void {
  const yPosition = y ?? doc.y;

  doc.save()
    .strokeColor(colour)
    .lineWidth(0.5)
    .moveTo(PAGE.margin, yPosition)
    .lineTo(PAGE.width - PAGE.margin, yPosition)
    .stroke()
    .restore();
}

/** Document title band with the type of document and its number. */
export function documentHeader(
  doc: Doc,
  options: {
    supplierName: string;
    supplierAddress: string[];
    supplierGstin?: string | null;
    supplierContact?: string | null;
    documentTitle: string;
    /** Printed under the title, e.g. "ORIGINAL FOR RECIPIENT". */
    documentCopy?: string;
  },
): void {
  const top = PAGE.margin;

  doc.save();

  doc.fillColor(COLOURS.brand)
    .font('Helvetica-Bold').fontSize(15)
    .text(options.supplierName, PAGE.margin, top, { width: CONTENT_WIDTH * 0.58 });

  doc.fillColor(COLOURS.muted).font('Helvetica').fontSize(8);
  for (const line of options.supplierAddress.filter(Boolean)) {
    doc.text(line, PAGE.margin, doc.y, { width: CONTENT_WIDTH * 0.58 });
  }

  if (options.supplierGstin) {
    doc.fillColor(COLOURS.ink).font('Helvetica-Bold').fontSize(8)
      .text(`GSTIN: ${options.supplierGstin}`, PAGE.margin, doc.y + 1);
  }
  if (options.supplierContact) {
    doc.fillColor(COLOURS.muted).font('Helvetica').fontSize(8)
      .text(options.supplierContact, PAGE.margin, doc.y);
  }

  // Document type, right-aligned against the supplier block.
  doc.fillColor(COLOURS.ink).font('Helvetica-Bold').fontSize(16)
    .text(options.documentTitle, PAGE.width / 2, top, {
      width: CONTENT_WIDTH / 2, align: 'right',
    });

  if (options.documentCopy) {
    doc.fillColor(COLOURS.faint).font('Helvetica').fontSize(7)
      .text(options.documentCopy, PAGE.width / 2, doc.y + 1, {
        width: CONTENT_WIDTH / 2, align: 'right',
      });
  }

  doc.restore();

  const headerBottom = Math.max(doc.y, top + 62) + 6;
  rule(doc, headerBottom, COLOURS.brand);
  doc.y = headerBottom + 8;
}

/**
 * Two side-by-side detail panels — "Billed to" against "Invoice details".
 * Returns the y position below the taller of the two.
 */
export function twoColumnPanel(
  doc: Doc,
  left: { heading: string; lines: Array<[string, string] | string> },
  right: { heading: string; lines: Array<[string, string] | string> },
): void {
  const top = doc.y;
  const gutter = 12;
  const columnWidth = (CONTENT_WIDTH - gutter) / 2;

  const renderPanel = (x: number, panel: typeof left): number => {
    doc.fillColor(COLOURS.faint).font('Helvetica-Bold').fontSize(7)
      .text(panel.heading.toUpperCase(), x, top, { width: columnWidth, characterSpacing: 0.6 });

    let y = doc.y + 2;

    for (const line of panel.lines) {
      if (typeof line === 'string') {
        if (!line) continue;
        doc.fillColor(COLOURS.ink).font('Helvetica').fontSize(8.5)
          .text(line, x, y, { width: columnWidth });
        y = doc.y;
        continue;
      }

      const [label, value] = line;
      if (!value) continue;

      doc.fillColor(COLOURS.muted).font('Helvetica').fontSize(8)
        .text(`${label}: `, x, y, { width: columnWidth, continued: true })
        .fillColor(COLOURS.ink).font('Helvetica-Bold')
        .text(value);

      y = doc.y;
    }

    return y;
  };

  const leftBottom = renderPanel(PAGE.margin, left);
  const rightBottom = renderPanel(PAGE.margin + columnWidth + gutter, right);

  doc.y = Math.max(leftBottom, rightBottom) + 8;
}

/**
 * Table with a banded header, automatic page breaks and a repeated header on
 * each new page.
 *
 * The page-break handling is the whole point: a 40-line order printed without
 * it silently loses every row past the first page.
 */
export function table(
  doc: Doc,
  columns: Column[],
  rows: Array<Record<string, unknown>>,
  options: { zebra?: boolean } = {},
): void {
  const rowPadding = 4;
  const headerHeight = 16;

  const drawHeader = (): void => {
    doc.save()
      .rect(PAGE.margin, doc.y, CONTENT_WIDTH, headerHeight)
      .fill(COLOURS.band)
      .restore();

    let x = PAGE.margin;
    const textY = doc.y + 4.5;

    doc.fillColor(COLOURS.ink).font('Helvetica-Bold').fontSize(7.5);

    for (const column of columns) {
      doc.text(column.header.toUpperCase(), x + 3, textY, {
        width: column.width - 6,
        align: column.align ?? 'left',
        lineBreak: false,
      });
      x += column.width;
    }

    // No restore() here — the save() above was already matched. An extra
    // restore pops a graphics state that was never pushed, corrupting the
    // stack for everything drawn afterwards.
    doc.y = textY + headerHeight - 4.5;
  };

  drawHeader();

  doc.font('Helvetica').fontSize(8);

  rows.forEach((row, index) => {
    // Measure the tallest cell before drawing, so a wrapped product name does
    // not overlap the row beneath it.
    let rowHeight = 0;
    const cells = columns.map((column) => {
      const text = column.value(row, index);
      const height = doc.heightOfString(text, { width: column.width - 6 });
      rowHeight = Math.max(rowHeight, height);

      return { column, text };
    });

    rowHeight += rowPadding * 2;

    // Leave room for the totals block rather than breaking immediately before it.
    if (doc.y + rowHeight > PAGE.height - PAGE.margin - 90) {
      doc.addPage();
      drawHeader();
      doc.font('Helvetica').fontSize(8);
    }

    if (options.zebra && index % 2 === 1) {
      doc.save().rect(PAGE.margin, doc.y, CONTENT_WIDTH, rowHeight).fill('#fafbfc').restore();
    }

    let x = PAGE.margin;
    const textY = doc.y + rowPadding;

    for (const { column, text } of cells) {
      doc.fillColor(COLOURS.ink).text(text, x + 3, textY, {
        width: column.width - 6,
        align: column.align ?? 'left',
      });
      x += column.width;
    }

    doc.y += rowHeight;
    rule(doc, doc.y, '#e6ebf0');
  });
}

/** Right-aligned label/value stack for invoice totals. */
export function totalsBlock(
  doc: Doc,
  entries: Array<{ label: string; value: string; bold?: boolean; rule?: boolean }>,
): void {
  const blockWidth = 210;
  const x = PAGE.width - PAGE.margin - blockWidth;

  // Keep the whole block together rather than splitting the total off its own
  // subtotals across a page break.
  if (doc.y + entries.length * 14 + 20 > PAGE.height - PAGE.margin) {
    doc.addPage();
  }

  for (const entry of entries) {
    if (entry.rule) {
      doc.save().strokeColor(COLOURS.rule).lineWidth(0.5)
        .moveTo(x, doc.y).lineTo(PAGE.width - PAGE.margin, doc.y).stroke().restore();
      doc.y += 3;
    }

    const y = doc.y;

    doc.fillColor(entry.bold ? COLOURS.ink : COLOURS.muted)
      .font(entry.bold ? 'Helvetica-Bold' : 'Helvetica')
      .fontSize(entry.bold ? 10 : 8.5)
      .text(entry.label, x, y, { width: blockWidth * 0.55, align: 'left' });

    doc.fillColor(COLOURS.ink)
      .font(entry.bold ? 'Helvetica-Bold' : 'Helvetica')
      .fontSize(entry.bold ? 10 : 8.5)
      .text(entry.value, x + blockWidth * 0.55, y, { width: blockWidth * 0.45, align: 'right' });

    doc.y = y + (entry.bold ? 15 : 12);
  }
}

export function labelledParagraph(doc: Doc, heading: string, body: string): void {
  doc.fillColor(COLOURS.faint).font('Helvetica-Bold').fontSize(7)
    .text(heading.toUpperCase(), PAGE.margin, doc.y, { characterSpacing: 0.6 });

  doc.fillColor(COLOURS.ink).font('Helvetica').fontSize(8.5)
    .text(body, PAGE.margin, doc.y + 1, { width: CONTENT_WIDTH });

  doc.y += 6;
}

/** Signature box, bottom-right, as expected on a despatch document. */
export function signatureBlock(doc: Doc, supplierName: string): void {
  const boxWidth = 190;
  const x = PAGE.width - PAGE.margin - boxWidth;
  const y = Math.max(doc.y + 10, PAGE.height - PAGE.margin - 68);

  doc.fillColor(COLOURS.muted).font('Helvetica').fontSize(8)
    .text(`For ${supplierName}`, x, y, { width: boxWidth, align: 'right' });

  doc.save().strokeColor(COLOURS.rule).lineWidth(0.5)
    .moveTo(x + 40, y + 42).lineTo(x + boxWidth, y + 42).stroke().restore();

  doc.fillColor(COLOURS.faint).fontSize(7.5)
    .text('Authorised Signatory', x, y + 45, { width: boxWidth, align: 'right' });

  doc.y = y + 58;
}

/**
 * Page numbering, applied after all content exists.
 *
 * Must run last: "Page 1 of 3" cannot be written until the document knows it
 * has three pages.
 */
export function paginate(doc: Doc, footerNote?: string): void {
  const range = doc.bufferedPageRange();

  for (let index = 0; index < range.count; index++) {
    doc.switchToPage(range.start + index);

    /*
     * Writing a footer is the one place a document legitimately needs to draw
     * in the bottom margin. pdfkit reacts to any text below that boundary by
     * adding a page — which then gets its own footer, and so on. Zeroing the
     * bottom margin for the duration of the write is the documented way to
     * suppress that; without it a one-page invoice comes out as three.
     */
    const originalBottom = doc.page.margins.bottom;
    doc.page.margins.bottom = 0;

    const y = PAGE.height - PAGE.margin + 6;

    doc.save();
    doc.fillColor(COLOURS.faint).font('Helvetica').fontSize(7);

    if (footerNote) {
      doc.text(footerNote, PAGE.margin, y, { width: CONTENT_WIDTH * 0.7, lineBreak: false });
    }

    doc.text(`Page ${index + 1} of ${range.count}`, PAGE.margin, y, {
      width: CONTENT_WIDTH, align: 'right', lineBreak: false,
    });

    doc.restore();
    doc.page.margins.bottom = originalBottom;
  }
}

export { COLOURS };
