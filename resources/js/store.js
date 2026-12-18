import { createStore } from "vuex";
import createPersistedState from "vuex-persistedstate";
import {
    clearServerCart,
    deleteCartItem,
    fetchCart,
    fetchMe,
    fetchRestaurantMenu,
    fetchRestaurantsByTypes,
    fetchSaved,
    fillCart,
    fetchTypes,
    importCart,
    logout,
    putCartItem,
    reorderCart,
    replaceCartLine,
    saveItem,
    sendCartItemOnUnload,
    setCartAt,
    unsaveItem
} from "./api";
import { assistantMutations, assistantState, createAssistantActions } from "./assistantModule.js";
import {
    canAddPlate,
    cartLines,
    chosenDeparture,
    createCartQueue,
    describeOptions,
    groupLines,
    lineKey,
    normalizeOptions,
    optionsKey,
    optionsPayload,
    unitPrice,
    isNewerSnapshot,
    linesCount,
    linesRestaurant,
    linesTotal,
    snapshotLines,
    toPagination,
    withOverrides
} from "./utils";

// other tabs of the same browser get every new cart at once (.claude/plans/PIANO_CARRELLO.md)
const CART_CHANNEL = "foodsy-cart";
// portions of one line (config/cart.php max_quantity)
const MAX_LINE_QUANTITY = 20;

const state = () => ({
    ...assistantState(),
    alltypes: [],
    // types the user is selecting to filter the restaurants
    typesSelected: [],
    // restaurants matching the selected types
    restByTypes: [],
    // details and menu of the open restaurant
    restaurant: {},
    // local cart (one entry per portion): the cart when the server cart is off (GET /api/cart = 404),
    // otherwise only the old localStorage cart waiting to be imported
    cart: [],
    // "pending" until GET /api/cart answers, then "server" or "local"
    cartMode: "pending",
    // last cart confirmed by the server ({ owner, version, restaurant, items, count, total })
    serverCart: null,
    // changes on their way to the server, shown at once, by line (plate + options, utils/plateOptions.js):
    // { [line]: { plate, quantity, options, details, unitPrice, seq } }
    cartOverrides: {},
    // messages about the cart, shown by CartNotice: [{ id, code, params }]
    cartNotices: [],
    cartOffline: false,
    // modal "you can't buy from two restaurants in the same order"
    warn: false,
    menuMobile: false,
    restPagination: {},
    menuPagination: {},
    // logged-in account from /api/me (null = guest); never saved in localStorage
    user: null,
    // the login invites offer the demo accounts (/api/me demo_login)
    demoLogin: false,
    // "Saved" of a customer (.claude/plans/PIANO_PREFERITI.md): ids with a heart, by kind ("restaurant" | "plate")
    saved: { restaurant: [], plate: [] },
    // invite to log in after a heart touched by a guest: { name } of what they wanted to save
    loginPrompt: null,
    // "replace the bag with this order?" (ReorderConfirm, .claude/plans/PIANO_RIORDINO.md): { orderId, restaurant } or null
    reorderAsk: null,
    // departure chosen in the bag (.claude/plans/PIANO_PARTENZA_ORDINI.md): { slug, at } or null = as soon as possible
    departure: null,
    // dish customisation sheet (PlateCustomizer, .claude/plans/PIANO_PERSONALIZZAZIONE.md): { plate, line } or null;
    // line = the bag line being edited, null = a new line
    customizing: null
});

const getters = {
    selectedTypesLenght: state => state.typesSelected.length,
    // the cart as every component reads it: lines { plate, quantity }, never the storage
    // (the lines of the same dish always one after the other: groupLines)
    cartLines: state =>
        state.cartMode === "server"
            ? groupLines(withOverrides(snapshotLines(state.serverCart), state.cartOverrides))
            : cartLines(state.cart),
    // false until the first answer of the server (the bag page shows "loading", not an empty bag)
    cartReady: state => state.cartMode !== "pending",
    cartCount: (state, getters) => linesCount(getters.cartLines),
    cartAmount: (state, getters) => linesTotal(getters.cartLines),
    // changes of the bag still on their way: the server has not priced them yet
    pricingPending: state => state.cartMode === "server" && Object.keys(state.cartOverrides).length > 0,
    // the bag priced with the promotions at the departure time ({ subtotal, discount, total, applied, hints, lines }):
    // null for the local cart, for an empty bag and while changes are on their way (the store never computes a discount)
    cartPricing: (state, getters) => (state.cartMode === "server" && !getters.pricingPending ? state.serverCart?.pricing ?? null : null),
    cartDiscount: (state, getters) => getters.cartPricing?.discount ?? 0,
    // what the customer pays: the priced total when the server has it, otherwise the list prices
    cartPayable: (state, getters) => getters.cartPricing?.total ?? getters.cartAmount,
    cartHints: (state, getters) => getters.cartPricing?.hints ?? [],
    // { id, slug } of the restaurant of the cart, null when empty
    cartRestaurant: (state, getters) => linesRestaurant(getters.cartLines),
    // every portion of a plate in the bag, whatever its options
    portionsOf: (state, getters) => plateId =>
        getters.cartLines.filter(l => l.plate.id == plateId).reduce((acc, l) => acc + l.quantity, 0),
    // the customised versions of a dish in the bag, in bag order (the dish as on the menu is not one)
    variantsOf: (state, getters) => plateId => getters.cartLines.filter(l => l.plate.id == plateId && l.line !== `${plateId}:`),
    // portions of one line (plate + options)
    lineQuantity: (state, getters) => key => getters.cartLines.find(l => l.line === key)?.quantity ?? 0,
    // hearts are for guests (invite to log in) and customers; partners and admins never see them
    canSave: state => !state.user || state.user.role === "customer",
    isSaved: state => (kind, id) => state.saved[kind]?.includes(Number(id)) ?? false
};

const mutations = {
    ...assistantMutations,
    fillTypesArray: (state, types) => {
        state.alltypes = types;
    },
    addType: (state, typeId) => {
        state.typesSelected.push(typeId);
    },
    pullType: (state, typeId) => {
        state.typesSelected = state.typesSelected.filter(e => e != typeId);
    },
    cleanSelectedTypes: state => {
        state.typesSelected = [];
    },
    fillRestByTypesArray: (state, restaurants) => {
        state.restByTypes = restaurants;
    },
    setDeparture: (state, departure) => {
        state.departure = departure;
    },
    fillRest: (state, restaurant) => {
        state.restaurant = restaurant;
    },
    addPlate: (state, plate) => {
        state.cart.push(plate);
    },
    // removes the LAST portion of that plate (by id): the first one stays, so rows
    // (listed by first portion) keep their position. Not in the cart: ignored
    removePlate: (state, plate) => {
        const index = state.cart.findLastIndex(e => e.id == plate.id);
        if (index >= 0) state.cart.splice(index, 1);
    },
    emptyCart: state => {
        state.cart = [];
    },
    setCartMode: (state, mode) => {
        state.cartMode = mode;
    },
    // answers can arrive out of order: an older cart of the same owner is ignored
    setServerCart: (state, snapshot) => {
        if (isNewerSnapshot(state.serverCart, snapshot)) state.serverCart = snapshot;
    },
    setCartOverride: (state, { plate, quantity, seq, options = null }) => {
        const key = lineKey(plate.id, options);
        const extra = optionsKey(options)
            ? { options: normalizeOptions(options), details: describeOptions(plate, options), unitPrice: unitPrice(plate, options) }
            : {};
        state.cartOverrides = { ...state.cartOverrides, [key]: { plate, quantity, seq, ...extra } };
    },
    // only the change that is done: a newer click on the same line keeps its own
    dropCartOverride: (state, { line, seq }) => {
        if (state.cartOverrides[line]?.seq !== seq) return;
        const { [line]: _done, ...rest } = state.cartOverrides;
        state.cartOverrides = rest;
    },
    openCustomizer: (state, { plate, line = null }) => {
        state.customizing = { plate, line };
    },
    closeCustomizer: state => {
        state.customizing = null;
    },
    pushCartNotice: (state, notice) => {
        // the same message twice in a row is shown once
        if (state.cartNotices.some(e => e.code === notice.code)) return;
        state.cartNotices = [...state.cartNotices, notice];
    },
    dropCartNotice: (state, id) => {
        state.cartNotices = state.cartNotices.filter(e => e.id !== id);
    },
    setCartOffline: (state, offline) => {
        state.cartOffline = offline;
    },
    askReorder: (state, ask) => {
        state.reorderAsk = ask;
    },
    closeReorder: state => {
        state.reorderAsk = null;
    },
    changeWarn: state => {
        state.warn = !state.warn;
    },
    toggleMenuMobile: state => {
        state.menuMobile = !state.menuMobile;
    },
    setRestPagination: (state, { current, last }) => {
        state.restPagination = { current, last };
    },
    setMenuPagination: (state, { current, last }) => {
        state.menuPagination = { current, last };
    },
    setUser: (state, user) => {
        state.user = user;
        // the hearts belong to the account: gone with it
        if (user?.role !== "customer") state.saved = { restaurant: [], plate: [] };
    },
    setDemoLogin: (state, on) => {
        state.demoLogin = on;
    },
    setSavedIds: (state, { restaurant, plate }) => {
        state.saved = { restaurant: restaurant.map(Number), plate: plate.map(Number) };
    },
    setSaved: (state, { kind, id, on }) => {
        const ids = state.saved[kind].filter(e => e !== Number(id));
        state.saved = { ...state.saved, [kind]: on ? [...ids, Number(id)] : ids };
    },
    openLoginPrompt: (state, prompt) => {
        state.loginPrompt = prompt;
    },
    closeLoginPrompt: state => {
        state.loginPrompt = null;
    }
};

// --- "Saved" (.claude/plans/PIANO_PREFERITI.md): a heart shows at once, then goes to the server. Clicks on the same
// item are sent one after the other (never a DELETE overtaken by its PUT); after an error the ids
// come again from the server, which is always right. Guests get the login invite, nothing is sent.
const createSavedActions = () => {
    const chains = {};

    return {
        loadSaved: async ({ state, commit }) => {
            if (state.user?.role !== "customer") return;
            try {
                const data = await fetchSaved();
                commit("setSavedIds", {
                    restaurant: (data?.restaurants ?? []).map(e => e.id),
                    plate: (data?.plates ?? []).map(e => e.id)
                });
            } catch (error) {
                console.error(error);
            }
        },
        toggleSaved: ({ state, getters, commit, dispatch }, { kind, id, name = "" }) => {
            if (!state.user) {
                commit("openLoginPrompt", { name });
                return Promise.resolve();
            }
            if (!getters.canSave) return Promise.resolve();

            const on = !getters.isSaved(kind, id);
            commit("setSaved", { kind, id, on });

            const key = `${kind}:${id}`;
            const send = () => (on ? saveItem(kind, id) : unsaveItem(kind, id));
            const run = (chains[key] ?? Promise.resolve()).then(send).catch(error => {
                console.error(error);
                if (error.response?.status === 401) {
                    // the session expired: a guest again, invited to log in
                    commit("setUser", null);
                    commit("openLoginPrompt", { name });
                    return;
                }
                return dispatch("loadSaved");
            });
            chains[key] = run;
            return run;
        }
    };
};

// --- cart: the only way components change it (.claude/plans/PIANO_CARRELLO.md) ---
// Server mode: a change shows at once (override), then goes to the server through a serial queue;
// every answer brings the whole cart, which replaces the confirmed one. Local mode (server cart off,
// GET /api/cart = 404): the local array, kept in localStorage. One set per store (queue, counters, channel).
const createCartActions = () => {
    const queue = createCartQueue();
    let seq = 0;
    let noticeId = 0;
    // GET /api/cart running: writes wait for it, so nothing is written to the wrong cart
    let loading = null;
    let channel = null;

    const notice = (commit, code, params = {}) => commit("pushCartNotice", { id: ++noticeId, code, params });

    // a cart from the server (answer, error or other tab): the newest one wins
    const applyCart = ({ state, commit, dispatch }, data, { broadcast = true } = {}) => {
        if (!data?.cart) return;
        commit("setServerCart", data.cart);
        // the next calls price the bag on the departure chosen for the restaurant it holds now
        setCartAt(chosenDeparture(state.departure, data.cart.restaurant?.slug));
        (data.notices ?? []).forEach(e => notice(commit, e.code, e.params));
        if (broadcast) channel?.postMessage(data.cart);
        // the session expired: requests are a guest's now, and so is the cart
        if (data.cart.owner === "guest" && state.user) {
            commit("setUser", null);
            notice(commit, "sessionExpired");
        }
    };

    const failed = (context, error) => {
        const { commit, dispatch } = context;
        const answer = error.response?.data;
        applyCart(context, answer);
        if (!error.response) {
            notice(commit, "offline");
        } else if (answer?.code === "other_restaurant") {
            // another tab filled the cart with another restaurant meanwhile
            if (!context.state.warn) commit("changeWarn");
        } else if (error.response.status === 403) {
            // banned: the server closed the session
            dispatch("loadUser");
        } else if (answer?.code) {
            notice(commit, "server", { message: answer.message });
        } else {
            notice(commit, "error");
            dispatch("loadCart");
        }
        if (!answer?.code) console.error(error);
    };

    // sends one change; an expired CSRF token (419) is renewed by a GET and the request tried once more
    const send = async (context, request, { lines, seqOf }) => {
        try {
            try {
                applyCart(context, await request());
            } catch (error) {
                if (error.response?.status !== 419) throw error;
                await fetchCart();
                applyCart(context, await request());
            }
        } catch (error) {
            failed(context, error);
        } finally {
            lines.forEach(line => context.commit("dropCartOverride", { line, seq: seqOf }));
        }
    };

    const canWrite = ({ state, commit }) => {
        if (!state.cartOffline) return true;
        notice(commit, "offline");
        return false;
    };

    return {
        // the departure of the bag changes (or is forgotten): the bag is priced again on the new time
        chooseDeparture: async ({ state, commit, dispatch, getters }, departure) => {
            commit("setDeparture", departure);
            // the menu on screen shows the offers of the new time
            const open = state.restaurant?.location?.slug;
            if (open && departure?.slug === open) dispatch("getMenuAndDetails", { slug: open, page: state.menuPagination.current ?? 1 });
            if (state.cartMode !== "server") return;
            setCartAt(chosenDeparture(departure, getters.cartRestaurant?.slug));
            await dispatch("loadCart");
        },
        // asked on every load: the server cart, or 404 when it is off (local cart)
        loadCart: async context => {
            const { state, commit, dispatch } = context;
            loading = (async () => {
                try {
                    // the first call does not know the restaurant of the bag yet: the choice of the store is for one restaurant
                    setCartAt(chosenDeparture(state.departure, state.departure?.slug));
                    const data = await fetchCart();
                    commit("setCartMode", "server");
                    applyCart(context, data, { broadcast: false });
                    if (state.cart.length) await dispatch("importLocalCart");
                } catch (error) {
                    if (state.cartMode === "pending") commit("setCartMode", "local");
                    if (error.response?.status === 404) return;
                    console.error(error);
                    notice(commit, "offline");
                }
            })();
            await loading;
            loading = null;
        },
        // the cart of the previous site version (localStorage), once: the server takes it only into an empty cart
        importLocalCart: async context => {
            const items = cartLines(context.state.cart).map(l => ({ plate_id: l.plate.id, quantity: l.quantity }));
            try {
                applyCart(context, await importCart(items));
                context.commit("emptyCart");
            } catch (error) {
                // kept in localStorage: tried again at the next load
                console.error(error);
            }
        },
        // absolute number of portions of a line: a plate with its options (none = as on the menu); 0 removes it
        setQuantity: async (context, { plate, quantity, options = null }) => {
            if (loading) await loading;
            const { state, getters, commit } = context;
            const target = Math.max(0, quantity);
            if (state.cartMode !== "server") {
                // the local cart (server cart off) has no customisation
                const current = getters.portionsOf(plate.id);
                for (let i = current; i < target; i++) commit("addPlate", { ...plate });
                for (let i = current; i > target; i--) commit("removePlate", plate);
                return;
            }
            if (!canWrite(context)) return;
            const mySeq = ++seq;
            const key = lineKey(plate.id, options);
            const payload = optionsPayload(options);
            commit("setCartOverride", { plate, quantity: target, seq: mySeq, options });
            const request = () => {
                if (target) return payload ? putCartItem(plate.id, target, payload) : putCartItem(plate.id, target);
                return payload ? deleteCartItem(plate.id, optionsKey(options)) : deleteCartItem(plate.id);
            };
            await queue.push(key, () => send(context, request, { lines: [key], seqOf: mySeq }));
        },
        // a plate of another restaurant opens the warning instead (false = not added)
        addOne: async ({ getters, commit, dispatch }, plate) => {
            if (loading) await loading;
            if (!canAddPlate(getters.cartRestaurant, plate)) {
                commit("changeWarn");
                return false;
            }
            await dispatch("setQuantity", { plate, quantity: getters.lineQuantity(lineKey(plate.id)) + 1 });
            return true;
        },
        removeOne: async ({ getters, dispatch }, plate) => {
            if (loading) await loading;
            await dispatch("setQuantity", { plate, quantity: getters.lineQuantity(lineKey(plate.id)) - 1 });
        },
        // the customisation sheet adds portions of a plate with its options (.claude/plans/PIANO_PERSONALIZZAZIONE.md);
        // another restaurant opens the warning instead (false = not added)
        addConfigured: async ({ getters, commit, dispatch }, { plate, options = null, quantity = 1 }) => {
            if (loading) await loading;
            if (!canAddPlate(getters.cartRestaurant, plate)) {
                commit("changeWarn");
                return false;
            }
            const current = getters.lineQuantity(lineKey(plate.id, options));
            await dispatch("setQuantity", { plate, options, quantity: Math.min(current + quantity, MAX_LINE_QUANTITY) });
            return true;
        },
        // stepper of a line of the bag (+1 / −1 keep its options)
        setLineQuantity: async ({ getters, dispatch }, { line, quantity }) => {
            const current = getters.cartLines.find(l => l.line === line);
            if (!current) return;
            await dispatch("setQuantity", { plate: current.plate, options: current.options, quantity });
        },
        // "Edit" of a line of the bag: it becomes `quantity` portions with the new options, in one request.
        // Same options = only the quantity changes
        replaceLine: async (context, { line, options = null, quantity }) => {
            if (loading) await loading;
            const { state, getters, commit, dispatch } = context;
            const current = getters.cartLines.find(l => l.line === line);
            if (!current) return;
            const key = lineKey(current.plate.id, options);
            if (key === line || state.cartMode !== "server") {
                await dispatch("setQuantity", { plate: current.plate, options, quantity });
                return;
            }
            if (!canWrite(context)) return;
            const mySeq = ++seq;
            const target = Math.min(getters.lineQuantity(key) + quantity, MAX_LINE_QUANTITY);
            commit("setCartOverride", { plate: current.plate, quantity: 0, seq: mySeq, options: current.options });
            commit("setCartOverride", { plate: current.plate, quantity: target, seq: mySeq, options });
            const from = optionsKey(current.options);
            await queue.push(`replace:${line}`, () =>
                send(context, () => replaceCartLine(current.plate.id, from, optionsPayload(options), quantity), {
                    lines: [line, key],
                    seqOf: mySeq
                })
            );
        },
        clearCart: async context => {
            if (loading) await loading;
            const { state, getters, commit } = context;
            if (state.cartMode !== "server") {
                commit("emptyCart");
                return;
            }
            if (!canWrite(context)) return;
            const mySeq = ++seq;
            // every line shown or on its way goes to 0 at once; waiting changes are dropped by the queue
            const lines = [
                ...getters.cartLines.map(l => ({ plate: l.plate, options: l.options })),
                ...Object.values(state.cartOverrides).map(o => ({ plate: o.plate, options: o.options ?? null }))
            ];
            lines.forEach(({ plate, options }) => commit("setCartOverride", { plate, quantity: 0, seq: mySeq, options }));
            const keys = [...new Set(lines.map(({ plate, options }) => lineKey(plate.id, options)))];
            await queue.push("*", () => send(context, clearServerCart, { lines: keys, seqOf: mySeq }), {
                reset: true
            });
        },
        // one-click reorder (.claude/plans/PIANO_RIORDINO.md): the bag becomes a past order. It waits for the changes
        // already on their way (same queue, no reset). { ok } or { ok: false, code: "local" | "cart_not_empty" | … }
        reorder: async (context, { orderId, fill = null, replace = false }) => {
            if (loading) await loading;
            if (context.state.cartMode !== "server") return { ok: false, code: "local" };
            if (!canWrite(context)) return { ok: false, code: "offline" };
            let result = { ok: false };
            await queue.push(`reorder:${orderId ?? "fill"}`, async () => {
                // an assistant proposal fills the bag the same way a past order does
                const request = () => (fill ? fillCart(fill, replace) : reorderCart(orderId, replace));
                try {
                    try {
                        applyCart(context, await request());
                    } catch (error) {
                        if (error.response?.status !== 419) throw error;
                        await fetchCart();
                        applyCart(context, await request());
                    }
                    result = { ok: true };
                } catch (error) {
                    const code = error.response?.data?.code;
                    if (code === "cart_not_empty") {
                        // another tab filled the bag meanwhile: the page asks before replacing it
                        applyCart(context, error.response.data);
                    } else {
                        failed(context, error);
                    }
                    result = { ok: false, code };
                }
            });
            return result;
        },
        dropCartNotice: ({ commit }, id) => commit("dropCartNotice", id),
        // other tabs, focus and connection (once per app): the cart stays the same everywhere
        watchCart: context => {
            const { commit, dispatch } = context;
            if (typeof window === "undefined" || channel) return;
            if (typeof BroadcastChannel !== "undefined") {
                channel = new BroadcastChannel(CART_CHANNEL);
                // Node (tests) only: the channel must not keep the process alive
                channel.unref?.();
                channel.onmessage = ({ data }) => applyCart(context, { cart: data, notices: [] }, { broadcast: false });
            }
            commit("setCartOffline", navigator.onLine === false);
            window.addEventListener("offline", () => commit("setCartOffline", true));
            window.addEventListener("online", () => {
                commit("setCartOffline", false);
                dispatch("loadCart");
            });
            document.addEventListener("visibilitychange", () => {
                if (document.visibilityState === "visible" && !queue.busy()) dispatch("loadCart");
            });
            // the page goes away with changes not yet confirmed: they leave anyway (keepalive), one per line
            window.addEventListener("pagehide", () => {
                if (context.state.cartMode !== "server") return;
                Object.values(context.state.cartOverrides).forEach(({ plate, quantity, options }) =>
                    sendCartItemOnUnload(plate.id, quantity, optionsPayload(options), optionsKey(options))
                );
            });
        },
        // for the tests: resolves when every change has been answered
        cartIdle: () => queue.idle()
    };
};

const actions = {
    getTypes: async ({ commit }) => {
        try {
            commit("fillTypesArray", await fetchTypes());
        } catch (error) {
            console.error(error);
        }
    },
    // restaurants matching the selected types (nothing to ask without types)
    getRestaurants: async ({ state, getters, commit }, page) => {
        if (!getters.selectedTypesLenght) return;
        try {
            const result = await fetchRestaurantsByTypes(state.typesSelected, page);
            commit("fillRestByTypesArray", result.data);
            commit("setRestPagination", toPagination(result));
        } catch (error) {
            console.error(error);
        }
    },
    // asked on every load: the session lives in the Laravel cookie, not in the store
    loadUser: async ({ commit, dispatch }) => {
        try {
            const { user, demoLogin, assistant } = await fetchMe();
            commit("setUser", user);
            commit("setDemoLogin", demoLogin);
            commit("setAssistantEnabled", assistant);
        } catch (error) {
            // 403 = banned account, logged out by the server
            commit("setUser", null);
        }
        await dispatch("loadSaved");
    },
    logoutUser: async ({ commit }) => {
        try {
            await logout();
        } finally {
            commit("setUser", null);
        }
    },
    getMenuAndDetails: async ({ commit, state }, { slug, page }) => {
        try {
            const restaurant = await fetchRestaurantMenu(slug, page, chosenDeparture(state.departure, slug));
            commit("fillRest", restaurant);
            commit("setMenuPagination", toPagination(restaurant.menu));
        } catch (error) {
            console.error(error);
        }
    }
};

// kept in localStorage: not the account (a stale or shared browser must not show it), not the server
// cart (the server has it) and not the open warning; the local cart only matters while the server cart is off
// nor the hearts and the login invite (they belong to the session)
const persisted = ({
    user,
    cartMode,
    serverCart,
    cartOverrides,
    cartNotices,
    cartOffline,
    warn,
    demoLogin,
    saved,
    loginPrompt,
    assistantEnabled,
    assistant,
    reorderAsk,
    customizing,
    ...rest
}) => rest;

// a new store for each app (and test): the state is restored from localStorage ("vuex")
const createAppStore = () =>
    createStore({
        plugins: [createPersistedState({ reducer: persisted })],
        state,
        getters,
        mutations,
        actions: { ...actions, ...createCartActions(), ...createSavedActions(), ...createAssistantActions() }
    });

export { createAppStore };
