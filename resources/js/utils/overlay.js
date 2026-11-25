// leaving animation of the overlays (ui.css "overlays: modals and sheets"): the caller adds the
// --leaving classes, waits here, then removes the overlay. Used by the Vue site and by jsBack.

// --duration-overlay of tokens.css
const OVERLAY_MS = 200;

// resolves when the animations running on `element` end; at once without animations (tests,
// old browsers), and never later than the overlay duration plus a margin (a stuck animation never
// keeps a dialog on screen)
const afterAnimation = (element, ms = OVERLAY_MS) =>
    new Promise(resolve => {
        const running = typeof element?.getAnimations === "function" ? element.getAnimations() : [];
        if (!running.length) {
            resolve();
            return;
        }
        const timer = setTimeout(resolve, ms + 100);
        Promise.all(running.map(animation => animation.finished))
            .catch(() => {})
            .then(() => {
                clearTimeout(timer);
                resolve();
            });
    });

// adds the leaving classes ([[element, className], ...]), waits for the animation of the last one,
// runs `done` (hide or remove the overlay) and only then takes the classes away: nothing flashes back
const leaveOverlay = async (parts, done = () => {}) => {
    const entries = parts.filter(([element]) => element);
    entries.forEach(([element, className]) => element.classList.add(className));
    await afterAnimation(entries.at(-1)?.[0]);
    done();
    entries.forEach(([element, className]) => element.classList.remove(className));
};

export { OVERLAY_MS, afterAnimation, leaveOverlay };
