// pure helpers of the review dialog (the focus trap is shared: utils/focusTrap.js)
import { FOCUSABLE, trapTarget } from "../../utils";

const COMMENT_MAX = 1000;

// the message to show for a failed save: the first validation error, "not allowed" or a generic one
const saveError = (error, t) => {
    const status = error?.response?.status;
    const errors = error?.response?.data?.errors;
    if (status === 422 && errors) return Object.values(errors).flat()[0] ?? t("reviews.error");
    return status === 403 ? t("reviews.forbidden") : t("reviews.error");
};

export { COMMENT_MAX, FOCUSABLE, saveError, trapTarget };
