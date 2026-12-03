import axios from "axios";

// "Saved" of the logged-in customer (.claude/plans/PIANO_PREFERITI.md). kind = "restaurant" | "plate"
const savedPath = (kind, id) => `/api/me/saved/${kind === "plate" ? "plates" : "restaurants"}/${id}`;

// { restaurants: [...], plates: [...] }, newest heart first; 401 for guests, 403 for partners and admins
const fetchSaved = async () => (await axios.get("/api/me/saved")).data;

// idempotent on the server: a repeated call changes nothing
const saveItem = async (kind, id) => (await axios.put(savedPath(kind, id))).data;
const unsaveItem = async (kind, id) => (await axios.delete(savedPath(kind, id))).data;

export { fetchSaved, saveItem, savedPath, unsaveItem };
