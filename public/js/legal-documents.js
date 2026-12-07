/** These page-level deterrents do not prevent screenshots, OCR or direct access to public images. */
document.querySelectorAll('[data-legal-document-viewer]').forEach((viewer) => {
    ['copy', 'cut', 'contextmenu', 'dragstart'].forEach((event) => {
        viewer.addEventListener(event, (action) => action.preventDefault());
    });
});
