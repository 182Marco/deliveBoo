// links of the login invites of the site (.claude/plans/PIANO_PREFERITI.md): the login page sends a customer back to
// `back` (LoginController); demo=1 opens the "Use test users" dialog at once (jsBack/demoAccounts.js)
const loginUrl = (back = "/", demo = false) => {
    const params = new URLSearchParams();
    if (back && back !== "/") params.set("back", back);
    if (demo) params.set("demo", "1");
    const query = params.toString();
    return query ? `/login?${query}` : "/login";
};

export { loginUrl };
