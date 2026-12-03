import { mapActions, mapGetters } from "vuex";
import { Icon } from "../Icon";
import { t } from "../../utils";

// heart of "Saved" (.claude/plans/PIANO_PREFERITI.md) on a restaurant or a plate. Customers save at once (the store
// sends it), guests get the login invite (LoginPrompt), partners and admins never see it.
// The parent places it (class on the root, e.g. over a photo): never inside a <router-link>
const saveButtonLogic = {
    name: "SaveButton",
    components: { Icon },
    props: {
        kind: { type: String, required: true, validator: value => ["restaurant", "plate"].includes(value) },
        id: { type: [Number, String], required: true },
        name: { type: String, default: "" },
        size: { type: Number, default: 20 }
    },
    data: () => ({
        pop: false
    }),
    computed: {
        ...mapGetters(["canSave", "isSaved"]),
        saved() {
            return this.isSaved(this.kind, this.id);
        }
    },
    methods: {
        ...mapActions(["toggleSaved"]),
        t,
        toggle() {
            // a little pop when the heart fills (only for an account: a guest sees the invite)
            this.pop = !this.saved && !!this.$store.state.user;
            this.toggleSaved({ kind: this.kind, id: Number(this.id), name: this.name });
        }
    }
};

export { saveButtonLogic };
