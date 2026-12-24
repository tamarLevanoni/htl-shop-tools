(function (root) {
    'use strict';

    // Coordinates are in PDF points, measured from the supplied Cheetah A4 output.
    const sheet = { width: 594, height: 841, columns: [18, 311.25], bottoms: [611.75, 410.5, 209.25, 7.88] };
    const cellWidth = 274.25;
    const cellHeight = 200.75;
    const millimetre = 72 / 25.4;

    function cell(position) {
        return { x: sheet.columns[position % 2], y: sheet.bottoms[Math.floor(position / 2)] };
    }

    function pageRectangles(page, pdfLib) {
        const contents = page.node.Contents();
        const entries = contents instanceof pdfLib.PDFArray ? contents.asArray() : [contents];
        const decoder = new TextDecoder('latin1');
        const rectangles = [];
        for (const entry of entries) {
            const stream = page.node.context.lookup(entry);
            if (!(stream instanceof pdfLib.PDFRawStream)) {
                continue;
            }
            const operators = decoder.decode(pdfLib.decodePDFRawStream(stream).decode());
            for (const match of operators.matchAll(/(-?[\d.]+)\s+(-?[\d.]+)\s+([\d.]+)\s+([\d.]+)\s+re\b/g)) {
                rectangles.push(match.slice(1).map(Number));
            }
        }
        return rectangles;
    }

    function locatePortalLabel(page, pdfLib) {
        const slots = new Set();
        for (const [x, y, width, height] of pageRectangles(page, pdfLib)) {
            if (Math.abs(width - 49.5) > .5 || Math.abs(height - 66.75) > .5) {
                continue;
            }
            for (let i = 0; i < 8; i++) {
                const slot = cell(i);
                if (Math.abs(x - slot.x - .75) < 2 && Math.abs(y - slot.y - 130.5) < 2) {
                    slots.add(i);
                }
            }
        }
        if (slots.size !== 1) {
            throw new Error('לא זוהתה מדבקה יחידה בדף צ׳יטה.');
        }
        return cell(slots.values().next().value);
    }

    function compactLabelBox(page, pdfLib) {
        const { width, height } = page.getSize();
        if (Math.abs(width - 283) > 2 || Math.abs(height - 283) > 2 || page.getRotation().angle !== 0) {
            return;
        }

        // The API's square page places its print frames in the upper part of the page.
        // Match both frames before trimming the unused area so other formats still fit whole.
        let frames;
        try {
            frames = pageRectangles(page, pdfLib);
        } catch {
            return;
        }
        const matches = (expected) => frames.some((frame) => frame.every((number, i) => Math.abs(number - expected[i]) < 1));
        if (!matches([5.25, 192.25, 272.25, 15.75]) || !matches([5.25, 112.75, 272.25, 77.25])) {
            return;
        }
        return { left: 4.5, right: 4.5 + cellWidth, bottom: 82, top: 82 + cellHeight };
    }

    async function embedLabel(output, bytes, pdfLib) {
        const source = await pdfLib.PDFDocument.load(bytes);
        if (source.getPageCount() !== 1) {
            throw new Error('קובץ המדבקה מכיל יותר מעמוד אחד.');
        }
        const page = source.getPage(0);
        const { width, height } = page.getSize();
        if (Math.abs(width - sheet.width) < 4 && Math.abs(height - sheet.height) < 4) {
            const sourceSlot = locatePortalLabel(page, pdfLib);
            return output.embedPage(page, {
                left: sourceSlot.x,
                right: sourceSlot.x + cellWidth,
                bottom: sourceSlot.y,
                top: sourceSlot.y + cellHeight,
            });
        }
        if (width > 430 || height > 430 || width < 50 || height < 50) {
            throw new Error('גודל מדבקת המקור אינו נתמך.');
        }
        return output.embedPage(page, compactLabelBox(page, pdfLib));
    }

    async function makeLabelSheet(labels, options, pdfLib) {
        const output = await pdfLib.PDFDocument.create();
        output.setTitle('Cheetah labels A4');
        let position = options.position;
        let page;
        const errors = [];
        let printed = 0;
        for (const label of labels) {
            let embedded;
            try {
                embedded = await embedLabel(output, label.bytes, pdfLib);
            } catch (error) {
                errors.push({ number: label.number, message: error.message });
                continue;
            }
            if (!page || position % 8 === 0) {
                page = output.addPage([sheet.width, sheet.height]);
            }
            const slot = cell(position % 8);
            const scale = Math.min(cellWidth / embedded.width, cellHeight / embedded.height);
            const width = embedded.width * scale;
            const height = embedded.height * scale;
            page.drawPage(embedded, {
                x: slot.x + (cellWidth - width) / 2 + options.offsetX * millimetre,
                y: slot.y + (cellHeight - height) / 2 - options.offsetY * millimetre,
                width,
                height,
            });
            printed++;
            position++;
        }
        return { pdf: printed ? await output.save() : null, printed, errors };
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { makeLabelSheet, cell };
    } else {
        root.thLodCheetahLabelSheet = { makeLabelSheet };
    }
})(typeof window === 'undefined' ? globalThis : window);
