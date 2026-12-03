import { mapGetters, mapMutations, mapState } from "vuex";
import { DemoHint, FoodImage, Icon, SaveButton, StarsBox } from "../../components";
import { loginUrl } from "../../components/DemoHint/DemoHint.utils.js";
import { fetchSaved } from "../../api";
import { formatPrice, t } from "../../utils";
import { savedIds, stillSaved } from "./MyFavourites.utils.js";

// "Saved" (.claude/plans/PIANO_PREFERITI.md): restaurants and dishes of the logged-in customer, newest heart first.
// The server decides who is logged in: a 401 shows the login invite with the test users (DemoHint),
// so the page works even before /api/me has filled the store
const myFavouritesLogic = {
    name: "MyFavourites",
    components: { DemoHint, FoodImage, Icon, SaveButton, StarsBox },
    data: () => ({
        // "loading" | "ready" | "guest" | "error"
        status: "loading",
        restaurants: [],
        plates: []
    }),
    computed: {
        ...mapState(["user"]),
        ...mapGetters(["isSaved"]),
        shownRestaurants() {
            return stillSaved(this.restaurants, "restaurant", this.isSaved);
        },
        shownPlates() {
            return stillSaved(this.plates, "plate", this.isSaved);
        },
        empty() {
            return !this.shownRestaurants.length && !this.shownPlates.length;
        },
        // back to "Saved" after the login
        back() {
            return this.$route?.fullPath ?? "/saved";
        },
        loginHref() {
            return loginUrl(this.back);
        }
    },
    watch: {
        // logged in from another tab, or a different account: load again
        user(user, previous) {
            const changed = (user?.id ?? null) !== (previous?.id ?? null);
            if (changed && (previous || this.status === "guest")) this.load();
        }
    },
    mounted() {
        this.load();
    },
    methods: {
        ...mapMutations(["setSavedIds"]),
        t,
        formatPrice,
        async load() {
            this.status = "loading";
            try {
                const data = await fetchSaved();
                this.restaurants = data.restaurants ?? [];
                this.plates = data.plates ?? [];
                this.setSavedIds(savedIds(data));
                this.status = "ready";
            } catch (error) {
                this.restaurants = [];
                this.plates = [];
                if (error?.response?.status === 401) {
                    this.status = "guest";
                    return;
                }
                console.error(error);
                this.status = "error";
            }
        },
        menuRoute(slug) {
            return { name: "restMenu", params: { slug } };
        }
    }
};

export { myFavouritesLogic };
