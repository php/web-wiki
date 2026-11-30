/**
 * JavsScript methods for the dokuwiki doodle plugin
 *
 * @author  Robert Rackl <spam11@doogie.de>
 * @date    January 2011
 */

document.addEventListener('click', function (event) {
    var button = event.target.closest('button[data-doodle-action]');
    if (!button || !button.form) return;

    var field = button.form.elements.namedItem(button.dataset.doodleAction);
    if (!field) return;

    field.value = button.dataset.doodleName;
    button.form.submit();
});
