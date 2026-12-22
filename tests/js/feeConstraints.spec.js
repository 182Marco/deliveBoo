import { describe, it, expect } from "vitest";
import { validateConstraints } from "../../resources/js/utils/feeConstraints.js";

describe("validateConstraints", () => {
    it("accepts empty values (no constraint)", () => {
        expect(validateConstraints({ cap: "", margin: "" })).toEqual({ cap: null, margin: null });
    });
    it("accepts valid values, also with a comma", () => {
        expect(validateConstraints({ cap: "18,5", margin: "0.75" })).toEqual({ cap: null, margin: null });
        expect(validateConstraints({ cap: "100", margin: "0" })).toEqual({ cap: null, margin: null });
        expect(validateConstraints({ cap: "0.01", margin: "1000" })).toEqual({ cap: null, margin: null });
    });
    it("rejects out-of-range values like the server", () => {
        expect(validateConstraints({ cap: "0", margin: "-1" })).toEqual({ cap: "range", margin: "range" });
        expect(validateConstraints({ cap: "101", margin: "1000.01" })).toEqual({ cap: "range", margin: "range" });
    });
    it("rejects text", () => {
        expect(validateConstraints({ cap: "abc", margin: "1e" })).toEqual({ cap: "number", margin: "number" });
    });
});
