// The answer of the assistant is text with a little markdown. It is turned into blocks that the template renders
// with plain interpolation: never v-html, never links or images (nothing the model writes can open an address)

// "a **b** c" -> [{ text: "a ", bold: false }, { text: "b", bold: true }, { text: " c", bold: false }]
const inlineParts = text => {
    const parts = [];
    const re = /\*\*([^*]+)\*\*/g;
    let last = 0;
    for (const match of text.matchAll(re)) {
        if (match.index > last) parts.push({ text: text.slice(last, match.index), bold: false });
        parts.push({ text: match[1], bold: true });
        last = match.index + match[0].length;
    }
    if (last < text.length) parts.push({ text: text.slice(last), bold: false });
    return parts.length ? parts : [{ text: "", bold: false }];
};

const cells = line =>
    line
        .trim()
        .replace(/^\|/, "")
        .replace(/\|$/, "")
        .split("|")
        .map(cell => inlineParts(cell.trim()));

const isTableRule = line => /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test(line);

// blocks: { type: "p", parts } | { type: "ul" | "ol", items: [parts] } | { type: "table", head: [parts], rows: [[parts]] }
const toBlocks = text => {
    const lines = String(text ?? "").replace(/\r\n/g, "\n").split("\n");
    const blocks = [];
    let paragraph = [];
    const flush = () => {
        if (paragraph.length) blocks.push({ type: "p", parts: inlineParts(paragraph.join(" ")) });
        paragraph = [];
    };
    for (let i = 0; i < lines.length; i++) {
        const line = lines[i];
        if (!line.trim()) {
            flush();
            continue;
        }
        const bullet = line.match(/^\s*[-*•]\s+(.*)$/);
        const numbered = line.match(/^\s*\d+[.)]\s+(.*)$/);
        if (bullet || numbered) {
            flush();
            const type = bullet ? "ul" : "ol";
            const last = blocks.at(-1);
            const item = inlineParts((bullet ?? numbered)[1]);
            if (last?.type === type) last.items.push(item);
            else blocks.push({ type, items: [item] });
            continue;
        }
        if (line.includes("|") && lines[i + 1] && isTableRule(lines[i + 1])) {
            flush();
            const head = cells(line);
            const rows = [];
            i += 2;
            while (i < lines.length && lines[i].includes("|") && lines[i].trim()) rows.push(cells(lines[i++]));
            i--;
            blocks.push({ type: "table", head, rows });
            continue;
        }
        const heading = line.match(/^\s*#{1,6}\s+(.*)$/);
        if (heading) {
            flush();
            blocks.push({ type: "p", parts: inlineParts(`**${heading[1].replace(/\*\*/g, "")}**`) });
            continue;
        }
        paragraph.push(line.trim());
    }
    flush();
    return blocks;
};

export { inlineParts, toBlocks };
