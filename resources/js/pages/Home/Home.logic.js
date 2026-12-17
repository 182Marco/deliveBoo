import { Content, DealsSection, Icon, Jumbotron, RestByTypes, TopRated, TypeSelection } from "../../components";
import { t } from "../../utils";

const homeLogic = {
    name: "Home",
    components: { Jumbotron, DealsSection, Content, Icon, TopRated, TypeSelection, RestByTypes },
    methods: {
        t
    }
};

export { homeLogic };
