import { describe, expect, it } from "vitest";
import { formatSql, sqlToText } from "../../resources/js/utils";

describe("formatSql", () => {
    it("puts every clause and every column on its own line", () => {
        const text = sqlToText("SELECT r.name, count(*) AS n, avg(p.price) FROM restaurants r JOIN plates p ON p.restaurant_id = r.id WHERE r.city = 'Zürich' AND p.price < 20 GROUP BY r.name ORDER BY n DESC LIMIT 5");
        expect(text).toBe(
            [
                "SELECT",
                "  r.name,",
                "  count(*) AS n,",
                "  avg(p.price)",
                "FROM restaurants r",
                "JOIN plates p ON p.restaurant_id = r.id",
                "WHERE r.city = 'Zürich'",
                "  AND p.price < 20",
                "GROUP BY r.name",
                "ORDER BY n DESC",
                "LIMIT 5"
            ].join("\n")
        );
    });

    it("keeps BETWEEN ... AND on one line and commas inside calls", () => {
        const text = sqlToText("select coalesce(a, 0) from t where d between '2026-01-01' and '2026-02-01' and x in (1, 2)");
        expect(text).toContain("  coalesce(a, 0)");
        expect(text).toContain("WHERE d between '2026-01-01' and '2026-02-01'".replace("WHERE", "where"));
        expect(text).toContain("  and x in (1, 2)");
    });

    it("indents a subquery", () => {
        const text = sqlToText("SELECT name FROM plates WHERE restaurant_id IN (SELECT id FROM restaurants WHERE city = 'Bern')");
        expect(text.split("\n").some(line => line.startsWith("  SELECT"))).toBe(true);
    });

    it("never changes a token, never loses text, and marks keywords", () => {
        const sql = "SELECT 'it''s' AS \"Quoted Name\", 42 FROM t -- comment\nORDER BY 1";
        const lines = formatSql(sql);
        const flat = lines.flatMap(line => line.tokens.map(token => token.text)).join("");
        expect(flat).toBe("SELECT'it''s'AS\"Quoted Name\",42FROMtORDERBY1");
        expect(lines[0].tokens[0]).toMatchObject({ text: "SELECT", kind: "keyword" });
        expect(lines.flatMap(l => l.tokens).find(token => token.text === "42").kind).toBe("number");
    });

    it("is forgiving with garbage and empty input", () => {
        expect(formatSql("")).toEqual([]);
        expect(() => formatSql("))) ((( ;; ~~ SELECT")).not.toThrow();
    });
});
