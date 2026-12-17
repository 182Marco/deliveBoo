// the login page of the customers, coming back to a page of the site afterwards (LoginController::isSafeBack:
// relative paths only)
const loginHref = path => `/login?back=${encodeURIComponent(path)}`;

export { loginHref };
