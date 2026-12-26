/* Clear the private result before a history snapshot and recheck the account on restoration. */
(function () {
    'use strict';

    window.addEventListener('pagehide', function () {
        const book = document.querySelector('.kramkit-my-prices');
        if (book) {
            book.replaceChildren();
        }
    });
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            window.location.reload();
        }
    });
}());
