/**
 * Multilify admin JavaScript.
 */

(function($) {
    'use strict';

    var l10n = window.multilifyAdmin || {};

    // The block editor moves the meta boxes into its own panel once it has
    // rendered, and moving an iframe reloads it. WordPress waits for the page
    // to finish loading before it builds an editor inside a meta box, but the
    // move can still come later, and then the translation editors showed an
    // empty page while their content sat in a document no longer on screen.
    // An editor that has lost its document is rebuilt. One in Code mode is
    // left alone: it shows the textarea.
    //
    // That includes an editor the move caught halfway through starting: it
    // waits for its content stylesheet to load in the document it wrote, which
    // is gone, so it never finishes and stays empty and dead. Its content is
    // still in the textarea, so only a finished editor is saved back first.
    // Nothing typed can be lost with it: until the block editor moves them,
    // the meta boxes sit in a hidden container (#metaboxes.hidden), and an
    // editor the move left stuck shows an empty frame that takes no input.
    function reviveEditor(frame) {
        var id = frame.id.replace(/_ifr$/, '');
        var editor = window.tinymce && window.tinymce.get(id);
        var settings = window.tinyMCEPreInit && window.tinyMCEPreInit.mceInit[id];

        if (!editor || !settings || editor.isHidden() || editor.getDoc() === frame.contentDocument) {
            return;
        }

        if (editor.initialized) {
            editor.save();
        }

        editor.remove();
        window.tinymce.init(settings);
    }

    // TinyMCE names every editor frame "Rich Text Area", so a screen reader
    // cannot tell the languages apart. The name the meta box passes as
    // aria_label goes on the frame instead, whenever one appears or reloads.
    function nameEditorFrame(frame) {
        var settings = window.tinyMCEPreInit && window.tinyMCEPreInit.mceInit[frame.id.replace(/_ifr$/, '')];

        if (settings && settings.aria_label) {
            frame.setAttribute('title', settings.aria_label);
        }
    }

    function reviveEditors() {
        $('iframe[id^="multilang_content_"]').each(function() {
            reviveEditor(this);
            nameEditorFrame(this);
        });
    }

    // A moved iframe loads again. Load does not bubble, so it is caught on
    // the way down instead.
    document.addEventListener('load', function(e) {
        if (e.target && 'IFRAME' === e.target.tagName && /^multilang_content_.+_ifr$/.test(e.target.id)) {
            reviveEditor(e.target);
            nameEditorFrame(e.target);
        }
    }, true);

    $(document).on('tinymce-editor-init', function(event, editor) {
        if (/^multilang_content_/.test(editor.id) && editor.iframeElement) {
            nameEditorFrame(editor.iframeElement);
        }
    });

    // And once the page has loaded, for a move that came before this ran.
    if ('complete' === document.readyState) {
        window.setTimeout(reviveEditors, 0);
    } else {
        $(window).on('load', function() {
            window.setTimeout(reviveEditors, 0);
        });
    }

    $(document).ready(function() {

        // Form validation for language code
        $('#lang_code').on('input', function() {
            var val = $(this).val();
            // Convert to lowercase and remove invalid characters
            val = val.toLowerCase().replace(/[^a-z]/g, '');
            $(this).val(val);
        });

        // Confirm a delete in the page rather than through window.confirm, which
        // renders as a browser chrome alert and cannot be styled.
        var $dialog = $('#multilify-confirm');
        var $page = $('#wpwrap');
        var pendingForm = null;
        var pendingAction = null;
        var lastFocus = null;

        // The page behind an open dialog is made inert, which needs the dialog
        // outside it: it is moved under body once.
        $dialog.appendTo(document.body);

        // The dialog is written for a delete. Make default asks through the
        // same dialog with words of its own, so the delete's are kept to put
        // back the next time a delete opens it.
        var $confirmTitle = $dialog.find('.multilify-dialog__title');
        var $confirmBody = $dialog.find('.multilify-dialog__body');
        var $confirmCancel = $dialog.find('[data-multilify-dialog-cancel]');
        var $confirmButton = $dialog.find('[data-multilify-dialog-confirm]');
        var deleteWords = {
            body: $confirmBody.text().trim(),
            cancel: $confirmCancel.text().trim(),
            button: $confirmButton.text().trim()
        };

        function closeDialog() {
            $dialog.attr('hidden', true);
            $page.removeAttr('inert');
            pendingForm = null;
            pendingAction = null;

            if (lastFocus) {
                $(lastFocus).trigger('focus');
                lastFocus = null;
            }
        }

        // The words come from the form, or from the button when an action
        // other than a form submit waits on the answer.
        function openDialog(form, languageName, action) {
            pendingForm = form;
            pendingAction = action || null;

            // A Delete inside a row menu is hidden with its menu, so focus
            // goes back to the button that opened the menu.
            var menu = $(form).closest('.mfy-menu').get(0);

            lastFocus = menu ? document.querySelector('[popovertarget="' + menu.id + '"]') : document.activeElement;

            var title = form.getAttribute('data-confirm-title');

            // A function, so a $ in the language name is never read as a pattern.
            $confirmTitle.text(title || (l10n.confirmDeleteTitle || 'Delete %s?').replace('%s', function() {
                return languageName;
            }));
            $confirmBody.text(form.getAttribute('data-confirm-body') || deleteWords.body);
            $confirmCancel.text(form.getAttribute('data-confirm-cancel') || deleteWords.cancel);

            // Only a delete is colored as destructive.
            $confirmButton
                .text(form.getAttribute('data-confirm-button') || deleteWords.button)
                .toggleClass('multilify-dialog__delete', !title);

            $page.attr('inert', '');
            $dialog.removeAttr('hidden');
            $dialog.find('[data-multilify-dialog-cancel]').trigger('focus');
        }

        $('form[data-multilify-confirm]').on('submit', function(e) {
            // The dialog re-submits this same form once confirmed.
            if (pendingForm === this) {
                return;
            }

            // attr, not data: data() would turn a language called "0" or "null" into a non-string.
            e.preventDefault();
            openDialog(this, $(this).attr('data-language') || '');
        });

        $dialog.on('click', '[data-multilify-dialog-cancel]', closeDialog);

        $dialog.on('click', '[data-multilify-dialog-confirm]', function() {
            var form = pendingForm;
            var action = pendingAction;

            // An action stays on the page, so focus goes back to its button.
            if (action) {
                closeDialog();
                action();
                return;
            }

            if (form) {
                $dialog.attr('hidden', true);
                $page.removeAttr('inert');
                lastFocus = null;
                form.submit();
            }
        });

        // Clicking the backdrop dismisses, the same as cancelling.
        $dialog.on('click', function(e) {
            if (e.target === this) {
                closeDialog();
            }
        });

        // An editor without the translations box loads this file without the
        // dialog, and an empty set has no hidden attribute to read.
        $(document).on('keydown', function(e) {
            if ($dialog.length && !$dialog.attr('hidden') && e.key === 'Escape') {
                closeDialog();
            }
        });

        // aria-modal only means anything if focus cannot walk out of the panel
        // into the page behind it.
        $dialog.on('keydown', function(e) {
            if (e.key !== 'Tab') {
                return;
            }

            var focusable = $dialog
                .find('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])')
                .filter(':visible');

            if (!focusable.length) {
                return;
            }

            var first = focusable.get(0);
            var last = focusable.get(focusable.length - 1);

            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
                return;
            }

            if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        });

        // Edit a language in its dialog. Closing it any way but Save drops
        // what was typed: the next opening shows the saved values.
        $('.multilify-edit-toggle').on('click', function() {
            var dialog = document.getElementById('multilify-edit-' + $(this).data('code'));

            if (dialog && 'function' === typeof dialog.showModal) {
                dialog.showModal();
                $(dialog).find('input[name="lang_name"]').trigger('focus');
            }
        });

        $('[data-multilify-edit]').each(function() {
            var dialog = this;
            var $fields = $(dialog).find('input[name="lang_name"], input[name="lang_flag"], input[name="lang_site_title"], input[name="lang_tagline"]');
            var $save = $(dialog).find('[data-multilify-edit-save]');

            // Save stays off until a field differs from what is saved.
            // The flag grid writes the field without an input event, so clicks count too.
            function updateSave() {
                var dirty = $fields.toArray().some(function(field) {
                    return field.value.trim() !== field.defaultValue.trim();
                });

                $save.prop('disabled', !dirty);
            }

            $(dialog).on('input change', 'input', updateSave);
            $(dialog).on('click', '.multilify-flagpicker__option', function() {
                window.setTimeout(updateSave, 0);
            });

            $(dialog).on('click', '[data-multilify-edit-close]', function() {
                dialog.close();
            });

            $(dialog).on('click', function(e) {
                if (e.target === dialog) {
                    dialog.close();
                }
            });

            dialog.addEventListener('close', function() {
                $(dialog).find('form').get(0).reset();
                $(dialog).find('[data-multilify-flaginput]').trigger('input');
                updateSave();
            });
        });

        // Copy a snippet to the clipboard, with a text selection fallback for
        // browsers that refuse the async clipboard API.
        $('[data-multilify-copy]').on('click', function() {
            var $button = $(this);
            var $label = $button.find('.multilify-copy__label');
            var text = $button.attr('data-multilify-copy');
            var original = $button.data('originalLabel');

            if (!original) {
                original = $label.text();
                $button.data('originalLabel', original);
            }

            // A live region inside a button is not reliably announced, so the
            // result is also written to a status region beside it.
            var $status = $button.siblings('[data-multilify-copy-status]');

            function report(message, ok) {
                $label.text(message);
                $status.text(message);
                $button.toggleClass('is-copied', ok);

                window.clearTimeout($button.data('resetTimer'));
                $button.data('resetTimer', window.setTimeout(function() {
                    $label.text(original);
                    $status.text('');
                    $button.removeClass('is-copied');
                }, 2000));
            }

            // execCommand is synchronous and needs no permission prompt, so it
            // reports a result even where the async API sits pending on one.
            if (copyWithExecCommand(text)) {
                report(l10n.copied || 'Copied', true);
                return;
            }

            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function() {
                    report(l10n.copied || 'Copied', true);
                }).catch(function() {
                    selectSnippet($button);
                    report(l10n.copyFailed || 'Press Ctrl+C to copy', false);
                });
                return;
            }

            selectSnippet($button);
            report(l10n.copyFailed || 'Press Ctrl+C to copy', false);
        });

        // Flag picker: the grid and the free text field stay in step, so whichever
        // one the user reaches for, the form submits a single value.
        $('[data-multilify-flagpicker]').each(function() {
            var $picker = $(this);
            var $input = $picker.find('[data-multilify-flaginput]');
            var $options = $picker.find('.multilify-flagpicker__option');

            // attr, not data: data() turns a flag that looks like a number or
            // JSON into one, and it then never matched the field's text.
            function markSelected(value) {
                $options.each(function() {
                    var isMatch = ($(this).attr('data-flag') === value);

                    $(this)
                        .toggleClass('is-selected', isMatch)
                        .attr('aria-checked', isMatch ? 'true' : 'false')
                        .attr('tabindex', isMatch ? '0' : '-1');
                });

                // With nothing chosen, or a taken flag typed in, the first flag
                // that can be picked stays keyboard reachable.
                if (!$options.filter('.is-selected:not(:disabled)').length) {
                    $options.not(':disabled').first().attr('tabindex', '0');
                }
            }

            $options.on('click', function(e) {
                var value = $(this).attr('data-flag');

                // Clicking the selected flag again clears it. Only a pointer
                // click: Space on a checked radio must leave it checked.
                if ($(this).hasClass('is-selected') && e.originalEvent && e.originalEvent.detail > 0) {
                    $input.val('');
                    markSelected('');
                    return;
                }

                $input.val(value);
                markSelected(value);
            });

            // Arrow keys move through the grid, as a radio group should.
            $options.on('keydown', function(e) {
                var keys = ['ArrowRight', 'ArrowLeft', 'ArrowDown', 'ArrowUp'];

                if (keys.indexOf(e.key) === -1) {
                    return;
                }

                e.preventDefault();

                // A flag another language shows is stepped over: selecting it
                // wrote it into the field while focus stayed behind, and the
                // next arrow press landed on it again.
                var $enabled = $options.not(':disabled');
                var index = $enabled.index(this);
                var step = (e.key === 'ArrowRight' || e.key === 'ArrowDown') ? 1 : -1;

                // In a right-to-left admin the grid starts on the right, so
                // the horizontal arrows swap direction.
                if (document.documentElement.dir === 'rtl' && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
                    step = -step;
                }

                var next = (index + step + $enabled.length) % $enabled.length;

                $enabled.eq(next).trigger('focus').trigger('click');
            });

            $input.on('input', function() {
                markSelected($(this).val());
            });

            markSelected($input.val());
        });

        // Copy original: one language's title, content and excerpt filled from
        // the original as it stands in the editor, saved or not. The slug is
        // left alone, it is the address.
        function readOriginal() {
            if (document.body.classList.contains('block-editor-page') && window.wp && window.wp.data && window.wp.data.select('core/editor')) {
                var store = window.wp.data.select('core/editor');

                return {
                    title: store.getEditedPostAttribute('title') || '',
                    content: store.getEditedPostContent() || '',
                    excerpt: store.getEditedPostAttribute('excerpt') || ''
                };
            }

            var main = window.tinymce && window.tinymce.get('content');
            var content = $('#content').val() || '';

            // The visual editor writes back to its textarea only on save, so it
            // is read directly, the way it would save: without the paragraphs
            // wpautop puts back on display.
            if (main && main.initialized && !main.isHidden()) {
                content = main.getContent();

                if (main.getParam('wpautop') && window.wp && window.wp.editor && window.wp.editor.removep) {
                    content = window.wp.editor.removep(content);
                }
            }

            return {
                title: $('#title').val() || '',
                content: content,
                excerpt: $('#excerpt').val() || ''
            };
        }

        function visualEditor(id) {
            var editor = window.tinymce && window.tinymce.get(id);

            return (editor && editor.initialized && !editor.isHidden()) ? editor : null;
        }

        function panelHasText(code) {
            var editor = visualEditor('multilang_content_' + code);
            var content = editor ? editor.getContent() : $('#multilang_content_' + code).val();

            return [$('#multilang_title_' + code).val(), content, $('#multilang_excerpt_' + code).val()].some(function(value) {
                return value && '' !== String(value).trim();
            });
        }

        function writeContent(id, content) {
            var editor = visualEditor(id);

            // wp.editor.autop() counts no HTML comment as a block tag, so the
            // visual editor wrapped every <!-- wp:... --> line in a paragraph
            // of its own and the saved translation no longer parsed as the
            // original's blocks. Block markup goes in through the Code tab.
            if (editor && /<!--\s*\/?wp:/.test(content) && window.switchEditors) {
                window.switchEditors.go(id, 'html');
                editor = null;
            }

            $('#' + id).val(content);

            // load() reads the textarea the way the editor's first load did,
            // wpautop included.
            if (editor) {
                editor.load();
                editor.setDirty(true);
            }
        }

        function copyOriginal(button) {
            var code = button.getAttribute('data-multilify-copy-original');
            var original = readOriginal();

            $('#multilang_title_' + code).val(original.title);
            $('#multilang_excerpt_' + code).val(original.excerpt);
            writeContent('multilang_content_' + code, original.content);

            if (window.wp && window.wp.a11y && window.wp.a11y.speak) {
                window.wp.a11y.speak(button.getAttribute('data-copied') || '');
            }
        }

        $('[data-multilify-copy-original]').on('click', function() {
            var button = this;

            if (!panelHasText(button.getAttribute('data-multilify-copy-original'))) {
                copyOriginal(button);
                return;
            }

            openDialog(button, '', function() {
                copyOriginal(button);
            });
        });

        // Auto-generate slug from title
        $('[id^="multilang_title_"]').on('blur', function() {
            var langCode = $(this).attr('id').replace('multilang_title_', '');
            var slugField = $('#multilang_slug_' + langCode);

            // Only auto-generate if slug is empty
            if (slugField.val() === '') {
                slugField.val(generateSlug($(this).val(), langCode));
            }
        });

        // Copy through a throwaway textarea; returns false when the browser
        // refuses, so the caller can fall back.
        function copyWithExecCommand(text) {
            var field = document.createElement('textarea');

            field.value = text;
            field.setAttribute('readonly', '');
            field.style.position = 'fixed';
            field.style.top = '-1000px';
            field.style.opacity = '0';

            document.body.appendChild(field);

            var selection = document.getSelection();
            var previous = selection.rangeCount ? selection.getRangeAt(0) : null;
            var active = document.activeElement;
            var copied = false;

            field.select();

            try {
                copied = document.execCommand('copy');
            } catch (e) {
                copied = false;
            }

            document.body.removeChild(field);

            // Selecting the field took focus with it, and removing the field
            // dropped focus to the page, so the next Tab started from the top.
            if (active && typeof active.focus === 'function') {
                active.focus();
            }

            // Restore whatever the user had selected before the click.
            if (previous) {
                selection.removeAllRanges();
                selection.addRange(previous);
            }

            return copied;
        }

        // Select the snippet so the keyboard shortcut can finish the job.
        function selectSnippet($button) {
            var node = $button.siblings('pre').get(0);

            if (!node || !window.getSelection) {
                return;
            }

            var range = document.createRange();

            range.selectNodeContents(node);
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(range);
        }

        // Generate slug helper function
        function generateSlug(text, langCode) {
            text = (text === null || text === undefined) ? '' : String(text);

            // German writes an umlaut out as a digraph, as the guide's /de/ueber-uns/ does.
            if (langCode === 'de') {
                var umlauts = { 'ä': 'ae', 'Ä': 'ae', 'ö': 'oe', 'Ö': 'oe', 'ü': 'ue', 'Ü': 'ue' };

                text = text.replace(/[äÄöÖüÜ]/g, function(ch) {
                    return umlauts[ch];
                });
            }

            // Letters that do not decompose into a base letter plus an accent.
            var map = {
                'ı': 'i', 'İ': 'i',
                'ß': 'ss',
                'æ': 'ae', 'Æ': 'ae',
                'œ': 'oe', 'Œ': 'oe',
                'ø': 'o', 'Ø': 'o',
                'ł': 'l', 'Ł': 'l',
                'đ': 'd', 'Đ': 'd'
            };

            // Transliterate before lowercasing so Turkish İ/I map correctly.
            // Every other accented letter is decomposed and its mark dropped,
            // so ñ, é and ç come out as n, e and c the way sanitize_title() does.
            return text
                .trim()
                .replace(/[ıİßæÆœŒøØłŁđĐ]/g, function(ch) {
                    return map[ch];
                })
                .normalize('NFD')
                .replace(/[\u0300-\u036f]/g, '')
                .toLowerCase()
                .replace(/[^\p{L}\p{N}\s_-]/gu, '')
                .replace(/[\s_-]+/g, '-')
                .replace(/^-+|-+$/g, '');
        }


    });


    // ---------------------------------------------------------------
    // Languages screen and translations box.
    $(function() {

        // Translations box: one tab per language, arrow keys move between them.
        $('[data-multilify-tabs]').each(function() {
            var $box = $(this);
            var $tabs = $box.find('[role="tab"]');

            function select($tab, focus) {
                $tabs.attr('aria-selected', 'false').attr('tabindex', '-1');
                $tab.attr('aria-selected', 'true').attr('tabindex', '0');
                $box.find('[role="tabpanel"]').removeClass('is-active');
                $('#' + $tab.attr('aria-controls')).addClass('is-active');

                if (focus) {
                    $tab.trigger('focus');
                }
            }

            $tabs.on('click', function() {
                select($(this), false);
            });

            $tabs.on('keydown', function(e) {
                var index = $tabs.index(this);
                var next = null;
                var forward = 'ArrowRight';
                var back = 'ArrowLeft';

                // Right to left, the first tab sits on the right and
                // ArrowRight moved to the previous one, against the eye.
                if ('rtl' === window.getComputedStyle(this.parentNode).direction) {
                    forward = 'ArrowLeft';
                    back = 'ArrowRight';
                }

                if (forward === e.key || 'ArrowDown' === e.key) {
                    next = (index + 1) % $tabs.length;
                } else if (back === e.key || 'ArrowUp' === e.key) {
                    next = (index - 1 + $tabs.length) % $tabs.length;
                } else if ('Home' === e.key) {
                    next = 0;
                } else if ('End' === e.key) {
                    next = $tabs.length - 1;
                }

                if (null !== next) {
                    e.preventDefault();
                    select($tabs.eq(next), true);
                }
            });
        });

        // Add a language: a dialog that fills its fields from the catalog.
        var add = document.querySelector('[data-multilify-add]');

        if (add && 'function' === typeof add.showModal) {
            var $add = $(add);
            var $code = $add.find('#lang_code');
            var $addressCode = $add.find('[data-multilify-add-code]');

            // The address in the code hint follows what is typed; an ellipsis
            // stands in until there is a code.
            function updatePreview() {
                var value = $code.val();

                $addressCode.text(value ? value : '\u2026');
            }

            $('[data-multilify-add-open]').on('click', function() {
                add.showModal();
                $add.find('[data-multilify-add-filter]').trigger('focus');
            });

            $add.on('click', '[data-multilify-add-close]', function() {
                add.close();
            });

            // A click on the backdrop closes it, as WordPress's own modals do.
            $add.on('click', function(e) {
                if (e.target === add) {
                    add.close();
                }
            });

            var $list = $add.find('[data-multilify-add-list]');
            var $filter = $add.find('[data-multilify-add-filter]');
            var $status = $add.find('[data-multilify-add-status]');

            $add.on('click', '.mfy-option, .mfy-tile[data-code]', function() {
                var $pick = $(this);

                $add.find('.is-picked').removeClass('is-picked');
                $add.find('.mfy-tile').attr('aria-pressed', 'false');
                $pick.addClass('is-picked');

                if ($pick.hasClass('mfy-tile')) {
                    $pick.attr('aria-pressed', 'true');
                }

                $code.val($pick.attr('data-code'));
                $add.find('#lang_name').val($pick.attr('data-name'));

                // The input event brings the flag grid in step with the flag.
                $add.find('#lang_flag').val($pick.attr('data-flag')).trigger('input');
                updatePreview();

                // A pick from the results closes them and leaves its name in the
                // search. The closed list took focus with it, which fell back to
                // the page, so it moves to the first field the pick filled in.
                if ($pick.hasClass('mfy-option')) {
                    $filter.val($pick.attr('data-name'));
                    $list.prop('hidden', true);
                    $status.text('');
                    $code.trigger('focus');
                }
            });

            // Matching ignores case and accents, so "viet" finds Tiếng Việt.
            function fold(text) {
                return String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase();
            }

            // The results open only while something is typed, and only with matches.
            $filter.on('input', function() {
                var query = fold($(this).val()).trim();
                var shown = 0;

                $add.find('.mfy-option').each(function() {
                    var $option = $(this);
                    var haystack = fold($option.attr('data-name') + ' ' + $option.attr('data-english') + ' ' + $option.attr('data-code'));
                    var match = '' !== query && -1 !== haystack.indexOf(query);

                    $option.prop('hidden', !match);
                    shown += match ? 1 : 0;
                });

                $list.prop('hidden', 0 === shown);

                // The results appear without moving focus, so their count is
                // read out from a polite status region instead.
                $status.text('' === query ? '' : (l10n.searchCount || 'Matching languages: %d').replace('%d', String(shown)));
            });

            $code.on('input', updatePreview);

            // Closed without adding (Escape, the close button, Cancel or the
            // backdrop): the next opening starts from an empty form.
            add.addEventListener('close', function() {
                $add.find('form').get(0).reset();
                $add.find('.is-picked').removeClass('is-picked');
                $add.find('.mfy-tile').attr('aria-pressed', 'false');
                $add.find('.mfy-option').prop('hidden', false);
                $add.find('[data-multilify-flaginput]').trigger('input');
                $list.prop('hidden', true);
                $status.text('');
                updatePreview();
            });
        }

        // Row menus: placed under their button, and closed before the delete
        // confirmation opens over them.
        $('.mfy-menu').each(function() {
            var menu = this;

            menu.addEventListener('toggle', function(e) {
                if ('open' !== e.newState) {
                    return;
                }

                var button = document.querySelector('[popovertarget="' + menu.id + '"]');
                var rect = button.getBoundingClientRect();

                menu.style.top = (rect.bottom + 4) + 'px';
                menu.style.left = Math.max(8, rect.right - menu.offsetWidth) + 'px';
            });

            $(menu).find('form').on('submit', function() {
                menu.hidePopover();
            });
        });
    });
})(jQuery);
