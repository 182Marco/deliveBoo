import { describe, expect, it } from "vitest";
import { addBracket, derivedFrom, errorsByRow, removeBracket, rowsFromSaved, setTo, setValue, toPayload } from "../../resources/js/utils/feeBrackets.js";

const sample = () => [
    { to: 20, value: 1.5 },
    { to: 50, value: 2.5 },
    { to: null, value: 4 },
];

describe("lower limits are derived, never typed", () => {
    it("the first starts at 0 and every next one where the previous ends", () => {
        expect(derivedFrom(sample())).toEqual([0, 20, 50]);
    });

    it("a set with one open bracket starts at 0", () => {
        expect(derivedFrom([{ to: null, value: 2 }])).toEqual([0]);
    });

    it("the payload carries the derived lower limits and empty upper limits as null", () => {
        expect(toPayload(sample())).toEqual([
            { from_amount: 0, to_amount: 20, value: 1.5 },
            { from_amount: 20, to_amount: 50, value: 2.5 },
            { from_amount: 50, to_amount: null, value: 4 },
        ]);
    });

    it("the saved list becomes rows with the same values", () => {
        expect(rowsFromSaved([{ from: 0, to: 20, value: 1.5 }, { from: 20, to: null, value: 2 }])).toEqual([
            { to: 20, value: 1.5 },
            { to: null, value: 2 },
        ]);
    });
});

describe("adding a bracket keeps the set whole", () => {
    it("with no rows it creates one open bracket", () => {
        expect(addBracket([], 10)).toEqual([{ to: null, value: 0 }]);
    });

    it("a new bracket goes before the open one, one step above where the open one starts", () => {
        const rows = addBracket(sample(), 10);
        expect(rows.map(r => r.to)).toEqual([20, 50, 60, null]);
        expect(derivedFrom(rows)).toEqual([0, 20, 50, 60]);
        expect(rows.at(-1).value).toBe(4);
    });

    it("the new bracket takes the value of the open one, so nothing changes until the admin edits it", () => {
        const rows = addBracket([{ to: null, value: 3 }], 5);
        expect(rows).toEqual([{ to: 5, value: 3 }, { to: null, value: 3 }]);
    });
});

describe("removing a bracket gives its range to a neighbour", () => {
    it("removing a middle bracket extends the one before it", () => {
        expect(removeBracket(sample(), 1)).toEqual([{ to: 50, value: 1.5 }, { to: null, value: 4 }]);
    });

    it("removing the open last bracket makes the one before it open", () => {
        expect(removeBracket(sample(), 2)).toEqual([{ to: 20, value: 1.5 }, { to: null, value: 2.5 }]);
    });

    it("removing the first bracket lets the next one start at 0", () => {
        expect(derivedFrom(removeBracket(sample(), 0))).toEqual([0, 50]);
    });

    it("an index outside the set changes nothing", () => {
        expect(removeBracket(sample(), 9)).toEqual(sample());
    });
});

describe("edits are immutable", () => {
    it("setTo and setValue return new lists", () => {
        const rows = sample();
        const next = setValue(setTo(rows, 0, 30), 1, 9);
        expect(next[0].to).toBe(30);
        expect(next[1].value).toBe(9);
        expect(rows[0].to).toBe(20);
    });
});

describe("server errors go to the row they belong to", () => {
    it("errors keyed by row and field are grouped by row index", () => {
        const out = errorsByRow({ "fixed.1.from_amount": ["gap"], "fixed.2.value": ["too high"], "fixed": ["empty"], "progressive.0.value": ["x"] }, "fixed");
        expect(out.byRow).toEqual({ 1: ["gap"], 2: ["too high"] });
        expect(out.set).toEqual(["empty"]);
    });
});
