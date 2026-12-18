// Makes a SELECT readable for a person (the "reasoning" box of the assistant): one clause per line, one column per line, AND/OR under the WHERE,
// subqueries indented. Pure and forgiving: whatever it does not understand stays as it was. It only arranges text, it never changes a token.

const MAJOR = ["SELECT", "FROM", "WHERE", "GROUP BY", "ORDER BY", "HAVING", "LIMIT", "OFFSET", "UNION ALL", "UNION", "INTERSECT", "EXCEPT", "WITH", "VALUES"];
const JOINS = ["LEFT JOIN", "RIGHT JOIN", "FULL JOIN", "INNER JOIN", "CROSS JOIN", "LEFT OUTER JOIN", "RIGHT OUTER JOIN", "FULL OUTER JOIN", "JOIN"];
const WORDS = new Set([
    ...MAJOR.flatMap(word => word.split(" ")),
    ...JOINS.flatMap(word => word.split(" ")),
    "AS", "ON", "AND", "OR", "NOT", "IN", "IS", "NULL", "LIKE", "ILIKE", "BETWEEN", "CASE", "WHEN", "THEN", "ELSE", "END", "DISTINCT", "ASC", "DESC",
    "OVER", "PARTITION", "FILTER", "EXISTS", "ANY", "ALL", "TRUE", "FALSE", "BY", "NULLS", "FIRST", "LAST", "INTERVAL", "CAST"
]);

// strings, quoted names, numbers, words, comments and punctuation (an unknown character is a token of its own)
const TOKEN = /'(?:[^']|'')*'|"[^"]*"|--[^\n]*|\/\*[\s\S]*?\*\/|\d+(?:\.\d+)?|[A-Za-z_][A-Za-z0-9_.]*|::|<=|>=|<>|!=|\|\||\S/g;

const tokenize = sql => [...String(sql).matchAll(TOKEN)].map(match => match[0]).filter(token => !token.startsWith("--") && !token.startsWith("/*"));

const kindOf = token => {
    if (token.startsWith("'")) return "string";
    if (/^\d/.test(token)) return "number";
    if (WORDS.has(token.toUpperCase())) return "keyword";
    return "plain";
};

// the keyword (one or two words) a clause starts with at position i, or ""
const clauseAt = (tokens, i) => {
    const pair = `${tokens[i]} ${tokens[i + 1] ?? ""}`.toUpperCase();
    const triple = `${pair} ${tokens[i + 2] ?? ""}`.toUpperCase();
    const one = String(tokens[i]).toUpperCase();
    for (const list of [JOINS, MAJOR]) {
        if (list.includes(triple)) return triple;
        if (list.includes(pair)) return pair;
        if (list.includes(one)) return one;
    }
    return "";
};

// -> [{ indent, tokens: [{ text, kind }] }]: lines of tokens, so the view can colour keywords with plain text interpolation (never v-html)
const formatSql = sql => {
    const tokens = tokenize(sql);
    const lines = [];
    let current = null;
    // each open parenthesis remembers the indent of its content
    const stack = [];
    let depth = 0;
    let inSelect = false;
    let inWhere = false;
    const start = indent => {
        current = { indent, tokens: [] };
        lines.push(current);
    };
    const push = text => {
        const previous = current.tokens.at(-1);
        const kind = kindOf(text);
        // no space before , ) :: or a call's ( (count(*)), none after ( or ::; keywords keep theirs (IN (...), AND (...))
        const glued = !previous || [",", ")", "::", ";"].includes(text) || previous.text === "(" || previous.text === "::" || (text === "(" && previous.kind === "plain");
        current.tokens.push({ text, kind, space: !glued });
    };
    let between = false;
    start(0);

    for (let i = 0; i < tokens.length; i++) {
        const token = tokens[i];
        const clause = clauseAt(tokens, i);
        const words = clause ? clause.split(" ").length : 0;
        if (clause && (MAJOR.includes(clause) || JOINS.includes(clause))) {
            // "ORDER BY" inside OVER (...) and "FROM" in EXTRACT(... FROM ...) stay on their line
            const insideCall = depth > 0 && stack[stack.length - 1]?.call;
            if (!insideCall) {
                if (current.tokens.length) start(depth * 2);
                inSelect = clause === "SELECT";
                inWhere = clause === "WHERE";
                for (let k = 0; k < words; k++) push(tokens[i + k]);
                i += words - 1;
                if (inSelect) {
                    // the first column goes on its own line below SELECT
                    start(depth * 2 + 2);
                }
                continue;
            }
        }
        if (token === "(") {
            const previous = tokens[i - 1] ?? "";
            const call = /^[A-Za-z_]/.test(previous) && !WORDS.has(previous.toUpperCase()) || ["OVER", "FILTER", "IN", "EXISTS", "ANY", "ALL", "CAST"].includes(previous.toUpperCase()) && tokens[i + 1]?.toUpperCase() !== "SELECT";
            const subquery = tokens[i + 1]?.toUpperCase() === "SELECT" || tokens[i + 1]?.toUpperCase() === "WITH";
            push(token);
            stack.push({ call: call && !subquery, select: inSelect, where: inWhere });
            depth++;
            if (subquery) {
                start(depth * 2);
                inSelect = false;
                inWhere = false;
            }
            continue;
        }
        if (token === ")") {
            const closed = stack.pop() ?? { call: true };
            depth = Math.max(0, depth - 1);
            if (!closed.call && current.tokens.length && lines.at(-1) === current && current.indent > depth * 2) {
                start(depth * 2);
            }
            push(token);
            inSelect = closed.select ?? inSelect;
            inWhere = closed.where ?? inWhere;
            continue;
        }
        if (token === "," && (!stack.length || !stack[stack.length - 1].call) && inSelect) {
            push(token);
            start(depth * 2 + 2);
            continue;
        }
        const upper = token.toUpperCase();
        if (upper === "BETWEEN") between = true;
        if ((upper === "AND" || upper === "OR") && inWhere && (!stack.length || !stack[stack.length - 1].call)) {
            // BETWEEN a AND b keeps its AND on the line
            if (upper === "AND" && between) between = false;
            else if (current.tokens.length) start(depth * 2 + 2);
        }
        push(token);
    }
    return lines.filter(line => line.tokens.length);
};

// the same arrangement as plain text (copying, tests)
const sqlToText = sql =>
    formatSql(sql)
        .map(line => " ".repeat(line.indent) + line.tokens.map((token, i) => (i && token.space ? " " : "") + token.text).join(""))
        .join("\n");

export { formatSql, sqlToText };
