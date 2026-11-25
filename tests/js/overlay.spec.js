// Overlay motion (ui.css "overlays: modals and sheets"): utils/overlay.js waits for the leaving
// animation before a modal or sheet is removed.
import { describe, it, expect, vi, afterEach } from "vitest";
import { OVERLAY_MS, afterAnimation, leaveOverlay } from "../../resources/js/utils/overlay.js";
import { readFileSync } from "node:fs";

afterEach(() => vi.useRealTimers());

const animated = () => {
    const element = document.createElement("div");
    let finish;
    element.getAnimations = () => [{ finished: new Promise(resolve => (finish = resolve)) }];
    return { element, finish: () => finish() };
};

describe("afterAnimation", () => {
    it("resolves at once without animations (jsdom, old browsers, no element)", async () => {
        await expect(afterAnimation(document.createElement("div"))).resolves.toBeUndefined();
        await expect(afterAnimation(null)).resolves.toBeUndefined();
    });

    it("waits for the running animation", async () => {
        const { element, finish } = animated();
        const done = vi.fn();
        afterAnimation(element).then(done);
        await Promise.resolve();
        expect(done).not.toHaveBeenCalled();
        finish();
        await new Promise(resolve => setTimeout(resolve, 0));
        expect(done).toHaveBeenCalled();
    });

    it("never waits much longer than the overlay duration", async () => {
        vi.useFakeTimers();
        const { element } = animated();
        const done = vi.fn();
        afterAnimation(element).then(done);
        await vi.advanceTimersByTimeAsync(OVERLAY_MS + 100);
        expect(done).toHaveBeenCalled();
    });
});

describe("leaveOverlay", () => {
    it("adds the leaving classes, hides after the animation, then takes the classes away", async () => {
        const backdrop = document.createElement("div");
        const { element: panel, finish } = animated();
        const seen = [];
        const leaving = leaveOverlay(
            [
                [backdrop, "ui-modal-backdrop--leaving"],
                [panel, "ui-modal--leaving"]
            ],
            () => seen.push(panel.classList.contains("ui-modal--leaving"))
        );
        expect(backdrop.classList.contains("ui-modal-backdrop--leaving")).toBe(true);
        expect(panel.classList.contains("ui-modal--leaving")).toBe(true);
        finish();
        await leaving;
        // still leaving while it was hidden: nothing flashes back
        expect(seen).toEqual([true]);
        expect(panel.classList.contains("ui-modal--leaving")).toBe(false);
        expect(backdrop.classList.contains("ui-modal-backdrop--leaving")).toBe(false);
    });
});

describe("the overlay motion of the design system", () => {
    const tokens = readFileSync("resources/css/tokens.css", "utf8");
    const ui = readFileSync("resources/css/ui.css", "utf8");

    it("is 0.2s, decelerating in and accelerating out", () => {
        expect(tokens).toContain("--duration-overlay: 200ms;");
        expect(tokens).toContain(`--duration-overlay: ${OVERLAY_MS}ms;`);
        expect(tokens).toMatch(/--ease-enter: cubic-bezier\(0, 0, 0\.2, 1\);/);
        expect(tokens).toMatch(/--ease-exit: cubic-bezier\(0\.4, 0, 1, 1\);/);
    });

    it("sheets slide from the bottom on phones and every overlay fades from 600px", () => {
        expect(ui).toMatch(/\.ui-modal--sheet \{[^}]*animation: ui-sheet-in var\(--duration-overlay\) var\(--ease-enter\)/);
        expect(ui).toMatch(/\.ui-modal--sheet-leaving \{[^}]*animation: ui-sheet-out var\(--duration-overlay\) var\(--ease-exit\) forwards/);
        expect(ui).toMatch(/\.ui-modal \{[^}]*animation: ui-fade-in var\(--duration-overlay\) var\(--ease-enter\)/);
        expect(ui).toMatch(/\.ui-modal--leaving \{[^}]*animation: ui-fade-out var\(--duration-overlay\) var\(--ease-exit\) forwards/);
        expect(ui).toMatch(/@media \(min-width: 600px\) \{\s*\.ui-modal-backdrop--sheet[\s\S]*?\.ui-modal--sheet \{[^}]*animation-name: ui-fade-in/);
    });
});
