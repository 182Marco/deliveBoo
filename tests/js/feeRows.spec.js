import { describe, expect, it } from "vitest";
import { orderByFrom, rowPayload } from "../../resources/js/utils/feeRows.js";

describe("orderByFrom", () => {
    it("puts the rows in the order of their lower bound and does not change the input", () => {
        const input = [{ from: "50" }, { from: "0" }, { from: "20.5" }];
        expect(orderByFrom(input).map(r => r.from)).toEqual(["0", "20.5", "50"]);
        expect(input.map(r => r.from)).toEqual(["50", "0", "20.5"]);
    });

    it("sends an incomplete row last, so it never moves the complete ones", () => {
        const sorted = orderByFrom([{ from: "" }, { from: "30" }, { from: "abc" }, { from: "10" }]);
        expect(sorted.map(r => r.from)).toEqual(["10", "30", "", "abc"]);
    });

    it("keeps the relative order of rows with the same lower bound", () => {
        const sorted = orderByFrom([{ from: "10", id: "a" }, { from: "10", id: "b" }]);
        expect(sorted.map(r => r.id)).toEqual(["a", "b"]);
    });
});

describe("rowPayload", () => {
    it("sends an empty upper bound as null: no limit", () => {
        expect(rowPayload({ from: "200", to: "", value: "0.25" })).toEqual({ from_amount: "200", to_amount: null, value: "0.25" });
    });

    it("keeps the bounds and the value as typed", () => {
        expect(rowPayload({ from: "0", to: "100", value: "25" })).toEqual({ from_amount: "0", to_amount: "100", value: "25" });
    });
});
