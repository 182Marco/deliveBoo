import { mapActions, mapState } from "vuex";
import { DepartureModal } from "../DepartureModal";
import { Icon } from "../Icon";
import { fetchDepartures } from "../../api";
import { currentLocale, departurePlan, isBookable, t, whenLabel } from "../../utils";

// when the order of the bag leaves (.claude/plans/PIANO_PARTENZA_ORDINI.md): at once, at the opening of a closed
// restaurant, or at the time chosen with "Schedule" (store: departure = { slug, at }).
// readonly (checkout): the same line without the button
const departureBoxLogic = {
    name: "DepartureBox",
    components: { DepartureModal, Icon },
    props: {
        // restaurant of the bag
        slug: { type: String, required: true },
        readonly: Boolean
    },
    data: () => ({
        // answer of GET /api/restaurants/{slug}/departures
        info: null,
        loading: true,
        failed: false,
        picking: false,
        now: Date.now()
    }),
    computed: {
        ...mapState(["departure"]),
        plan() {
            return departurePlan(this.info, this.departure, this.slug);
        },
        text() {
            if (this.plan.kind === "asap") return t("departure.asap");
            const when = whenLabel(this.plan.at, this.now, currentLocale(), t);
            return this.plan.kind === "opening" ? t("departure.opening", { when }) : t("departure.scheduled", { when });
        }
    },
    created() {
        this.load();
    },
    watch: {
        slug() {
            this.load();
        }
    },
    methods: {
        ...mapActions({ setDeparture: "chooseDeparture" }),
        t,
        async load() {
            this.loading = true;
            this.failed = false;
            try {
                this.info = await fetchDepartures(this.slug);
                this.now = Date.now();
                // a choice gone by, of another restaurant or no longer bookable is forgotten
                if (this.departure && (this.departure.slug !== this.slug || !isBookable(this.info.days, this.departure.at))) {
                    this.setDeparture(null);
                }
            } catch (error) {
                console.error(error);
                this.info = null;
                this.failed = true;
            } finally {
                this.loading = false;
            }
        },
        choose(at) {
            this.setDeparture(at ? { slug: this.slug, at } : null);
            this.picking = false;
        }
    }
};

export { departureBoxLogic };
