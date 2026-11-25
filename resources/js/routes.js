import { createRouter, createWebHistory } from "vue-router";
import { Cart, Home, MyFavourites, MyOrders, NotFound, Payment, RestMenu, SingleTypeRest, SuccessPage } from "./pages";

const routes = [
    { path: "/", name: "home", component: Home },
    { path: "/chosen-restaurant-menu-and-details/:slug", name: "restMenu", component: RestMenu },
    { path: "/Restaurants-matching-the-single-type-you-choose/:id", name: "singleType", component: SingleTypeRest },
    { path: "/your-cart", name: "cart", component: Cart },
    { path: "/payment", name: "payment", component: Payment },
    {
        path: "/well-done!Successfull-payment!Your-order-has-been-confirmed",
        name: "success",
        component: SuccessPage
    },
    // orders of the logged-in account (the page itself asks to log in when needed)
    { path: "/my-orders", name: "myOrders", component: MyOrders },
    // "Saved": hearts of the logged-in customer (the page itself asks to log in when needed)
    { path: "/saved", name: "saved", component: MyFavourites },
    // catch-all (Vue Router 4 syntax for the old "*")
    { path: "/:pathMatch(.*)*", component: NotFound }
];

// back/forward restores the position; "#explore"-like links land below the sticky header;
// any other navigation starts at the top of the new page
const HEADER_OFFSET = 88;

const scrollBehavior = (to, from, savedPosition) => {
    if (savedPosition) return savedPosition;
    if (to.hash) return { el: to.hash, top: HEADER_OFFSET, behavior: "smooth" };
    if (to.path !== from.path) return { top: 0 };
    return false;
};

const router = createRouter({
    history: createWebHistory(),
    linkExactActiveClass: "active",
    scrollBehavior,
    routes
});

export { router };
