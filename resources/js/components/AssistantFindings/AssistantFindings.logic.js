import { t } from "../../utils";

// the moderation report of the assistant (admin only, .claude/plans/PIANO_ASSISTENTE_AI.md, H): reviews picked by the model, checked
// and rebuilt by the server. It only reports: hiding a review stays a human action in the backoffice (the link opens exactly these reviews).
const assistantFindingsLogic = {
    name: "AssistantFindings",
    props: { findings: { type: Object, required: true } },
    methods: { t }
};

export { assistantFindingsLogic };
