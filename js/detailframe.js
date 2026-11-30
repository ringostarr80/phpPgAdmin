'use strict';

// A page of the detail frame that was opened on its own, e.g. in a new tab, reloads itself inside the frames, so the
// browser tree is shown next to it (see Website::belongsInTheDetailFrame() and Index::detailPage()). Not so in a
// window that another one opened, like the login form that the SQL window of the top bar leads to (see js/topbar.js).
if (window === window.top && window.opener === null) {
    const page = location.pathname.split('/').pop() + location.search;

    location.replace(`index.php?${new URLSearchParams({ detail: page })}`);
}
