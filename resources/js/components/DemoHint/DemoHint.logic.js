import { mapState } from "vuex";
import { Icon } from "../Icon";
import { t } from "../../utils";
import { loginUrl } from "./DemoHint.utils.js";

// "Just looking around? Log in in one second with a test user": the dashed ui-demo link under every login
// invite of the site, only while the demo accounts are on (/api/me demo_login). Opens the login page with
// the test users dialog already open and comes back to `back` after the login
const demoHintLogic = {
    name: "DemoHint",
    components: { Icon },
    props: {
        // where the login brings the customer back (default: the page that shows the hint)
        back: { type: String, default: null }
    },
    computed: {
        ...mapState(["demoLogin"]),
        href() {
            return loginUrl(this.back ?? this.$route?.fullPath ?? "/", true);
        }
    },
    methods: {
        t
    }
};

export { demoHintLogic };
