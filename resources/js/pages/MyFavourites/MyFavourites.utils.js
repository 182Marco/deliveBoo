// pure helpers of the "Saved" page

// the items still saved: a heart removed on the page hides its card at once (and shows it again
// if the server refuses), without loading the page again
const stillSaved = (items, kind, isSaved) => items.filter(item => isSaved(kind, item.id));

// ids of the page answer, in the shape of the store (setSavedIds)
const savedIds = data => ({
    restaurant: (data?.restaurants ?? []).map(e => e.id),
    plate: (data?.plates ?? []).map(e => e.id)
});

export { savedIds, stillSaved };
