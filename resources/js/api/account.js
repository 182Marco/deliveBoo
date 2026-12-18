import axios from "axios";

// the logged-in account (null for guests): same session cookie as the Laravel pages (Sanctum SPA mode),
// and whether the login invites may offer the demo accounts (config/demo.php)
const fetchMe = async () => {
    const { data } = await axios.get("/api/me");
    return { user: data.user ?? null, demoLogin: !!data.demo_login, assistant: !!data.assistant };
};

// laravel/ui logout; axios adds the X-XSRF-TOKEN header itself (same origin)
const logout = async () => {
    await axios.post("/logout");
};

// "My orders" of the logged-in account: a Laravel paginator; a guest gets 401 (the page shows the login)
const fetchMyOrders = async (page = 1) => (await axios.get("/api/me/orders", { params: { page } })).data;

export { fetchMe, fetchMyOrders, logout };
