/**
 * Resets the log selected by the button and reloads after a successful reset.
 *
 * @param {MouseEvent} event The reset button click.
 * @return {void}
 */
export function __meros_reset_log(event) {
    event.preventDefault();

    const button = event.currentTarget;
    if (!button || !button.dataset.nonce) return;

    const action = button.dataset.logAction || 'meros-reset-mail-logs';
    const name = button.dataset.logName || 'mail';
    const nonce  = button.dataset.nonce;

    const data = new FormData();
    data.append('action', action);
    data.append('nonce', nonce);

    fetch(ajaxurl, {
        method: 'POST',
        body: data,
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else if (data.data && data.data.message) {
            const message = data.data.message;
            console.error(`Could not reset ${name} log: `, message);
        } else {
            console.error(`Could not reset ${name} log.`);
        }
    })
    .catch((error) => {
        console.error(`Could not reset ${name} log: `, error);
    });
}