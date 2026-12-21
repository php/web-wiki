/**
 * Check RFC tags on the server before the edit form is saved, so mistakes are fixed while the text is still in the editor
 */
jQuery(function () {
    const form = document.getElementById('dw__editform');
    const textarea = document.getElementById('wiki__text');
    if (!form || !textarea) return;

    let validated = false;

    const showErrors = function (errors) {
        let box = document.getElementById('plugin_rfc__errors');
        if (!box) {
            box = document.createElement('div');
            box.id = 'plugin_rfc__errors';
            box.className = 'error plugin_rfc_error';
            box.setAttribute('role', 'alert');
            form.parentNode.insertBefore(box, form);
        }
        box.textContent = LANG.plugins.rfc.save_blocked;
        const list = document.createElement('ul');
        errors.forEach(function (error) {
            const item = document.createElement('li');
            item.textContent = error;
            list.appendChild(item);
        });
        box.appendChild(list);
        box.scrollIntoView({block: 'center'});
    };

    const clearErrors = function () {
        const box = document.getElementById('plugin_rfc__errors');
        if (box) box.remove();
    };

    const submit = function (submitter) {
        validated = true;
        if (form.requestSubmit) {
            form.requestSubmit(submitter);
            return;
        }
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = submitter.name;
        hidden.value = submitter.value;
        form.appendChild(hidden);
        form.submit();
    };

    form.addEventListener('submit', function (event) {
        const submitter = event.submitter;
        if (validated || !submitter || submitter.name !== 'do[save]') return;
        if (textarea.value.indexOf('<rfc') === -1) return;

        event.preventDefault();
        const field = function (name) {
            const input = form.querySelector('input[name="' + name + '"]');
            return input ? input.value : '';
        };
        jQuery.post(DOKU_BASE + 'lib/exe/ajax.php', {
            call: 'plugin_rfc_validate',
            id: field('id'),
            prefix: field('prefix'),
            wikitext: textarea.value,
            suffix: field('suffix')
        }, null, 'json')
            .done(function (errors) {
                if (!Array.isArray(errors) || errors.length === 0) {
                    clearErrors();
                    submit(submitter);
                    return;
                }
                showErrors(errors);
                // edit.js disarmed the unsaved-changes guard when Save was clicked
                window.textChanged = true;
                window.onbeforeunload = function () {
                    if (window.textChanged) return LANG.notsavedyet;
                };
                textarea.focus();
            })
            // the server repeats the check on save, so a failed request must not trap the editor
            .fail(function () {
                submit(submitter);
            });
    });
});
