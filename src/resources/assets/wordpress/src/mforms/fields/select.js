const mformsSelect = () => {
    return {
        name: null,
        originalName: null,
        formId: null,
        multiple: false,
        searchable: false,
        allowsAdd: false,
        ts: null,
        tsDataItem: null,
        tsDataItemValue: null,
        ajaxUrl: null,
        ajaxNonce: null,
        ajaxAction: null,
        isRepeaterField: false,

        init() {
            if (this.$el.tagName !== 'SELECT') return;

            this.name         = this.$el.name || null;
            this.originalName = this.$el.dataset.originName || null;

            this.multiple   = this.$el.hasAttribute('multiple');
            this.searchable = this.$el.hasAttribute('ts-searchable');
            this.allowsAdd  = this.$el.hasAttribute('ts-allow-add');

            this.ajaxUrl    = this.$el.dataset.ajaxUrl || null;
            this.ajaxNonce  = this.$el.dataset.ajaxNonce || null;
            this.ajaxAction = 'meros_handle_lookup_query';
            
            const form = this.$el.closest('.mforms-form');
            if (form) {
                this.formId = form.id;
            }

            this.isRepeaterField = this.$el.hasAttribute('data-repeater-field-name');

            if (!this.isRepeaterField) {
                this.$el.removeAttribute('data-ajax-url');
                this.$el.removeAttribute('data-ajax-nonce');
            }

            const repeaterTemplateField = 
                this.$el.hasAttribute('data-repeater-field-name') && 
                this.$el.closest('.meros-repeater-table-row--template') !== null;

            if ((this.multiple || this.searchable) && !repeaterTemplateField) {
                this.initTomSelect(this.$el);
            }
        },

        getValue() {
            if (!this.ts) {
                const select = this.resolveElement();
                if (!select) return null;

                if (select.multiple) {
                    const values = Array.from(select.selectedOptions, option => option.value);
                    return values.length > 0 ? values : null;
                }

                return select.value || null;
            }

            return this.ts.getValue();
        },

        setValue(value) {
            if (this.ts) {
                this.ts.setValue(value ?? '', true);
                return;
            }

            const select = this.resolveElement();
            if (!select) return;

            if (select.multiple) {
                const values = new Set((Array.isArray(value) ? value : [value]).map(item => String(item ?? '')));
                Array.from(select.options).forEach(option => {
                    option.selected = values.has(option.value);
                });
            } else {
                select.value = value ?? '';
            }
        },

        setOptions(options) {
            const select = this.resolveElement();
            if (!select) return;

            const currentValue = this.getValue();
            const normalizedOptions = Array.isArray(options) ? options : [];
            const values = new Set(normalizedOptions.map(option => String(option.value)));
            const nextValue = Array.isArray(currentValue)
                ? currentValue.filter(value => values.has(String(value)))
                : values.has(String(currentValue ?? '')) ? currentValue : null;

            if (this.ts) {
                this.ts.clear(true);
                this.ts.clearOptions();
                this.ts.addOptions(normalizedOptions.map(option => ({
                    value: String(option.value),
                    text: String(option.label ?? option.value),
                    disabled: Boolean(option.disabled)
                })));
                this.setValue(nextValue);
                this.ts.refreshOptions(false);
                return;
            }

            select.replaceChildren(...normalizedOptions.map(option => {
                const element = new Option(String(option.label ?? option.value), String(option.value));
                element.disabled = Boolean(option.disabled);
                return element;
            }));
            this.setValue(nextValue);
        },

        destroy() {
            if (this.ts) {
                this.ts.destroy();
            }
        },

        initTomSelect(el) {
            if (this.ts) {
                this.destroy();
            }

            const plugins = this.multiple ? {
                remove_button: {
                    title: 'Remove'
                }
            } : {};

            const sortField = [{ field: '$order' }, { field: '$score' }];
            const maxItems = this.multiple ? null : 1;

            const lookup = this.ajaxUrl && this.ajaxNonce && this.ajaxAction;
            const preview = el.closest('[data-builder-repeater-preview]');
            const blockRepeater = el.dataset.merosBlockLookupField
                ? el.closest('[data-meros-block-repeater]')
                : null;

            const load = lookup || blockRepeater
                ? (query, callback) => {
                    if (query.length < 3) {
                        callback();
                        return;
                    }

                    if (!blockRepeater && (!this.name || !this.originalName || !this.ajaxUrl || !this.ajaxNonce)) return;

                    const params = blockRepeater
                        ? new URLSearchParams({
                            action: blockRepeater.dataset.merosBlockRepeater,
                            nonce: blockRepeater.dataset.ajaxNonce,
                            mode: 'lookup',
                            field: el.dataset.merosBlockLookupField,
                            search: query,
                        })
                        : preview ? new URLSearchParams({
                            action: preview.dataset.repeaterDefaultsAction,
                            nonce: preview.dataset.repeaterDefaultsNonce,
                            post_id: preview.dataset.postId,
                            mode: 'lookup',
                            columns: preview.dataset.columns,
                            field_name: el.dataset.repeaterFieldName,
                            search: query,
                        })
                        : new URLSearchParams({
                            action: this.ajaxAction,
                            nonce: this.ajaxNonce,
                            lookup_name: this.name,
                            lookup_original_name: this.originalName,
                            search: query,
                        });

                    if (!blockRepeater && !preview && this.formId) params.set('form_id', this.formId);
                    if (blockRepeater?.hasAttribute('data-meros-block-repeater-row')) {
                        params.set('row', blockRepeater.dataset.merosBlockRepeaterRow);
                        params.set('value', blockRepeater.dataset.merosBlockRepeaterValue);
                    }
                    const request = blockRepeater
                        ? fetch(blockRepeater.dataset.ajaxUrl, { method: 'POST', body: params })
                        : fetch(`${preview ? preview.dataset.repeaterDefaultsUrl : this.ajaxUrl}?${params}`);

                    request
                        .then(response => response.json())
                        .then(data => {
                            if (data.success && data.data && data.data.results) {
                                const results = Array.isArray(data.data.results)
                                    ? data.data.results
                                    : Object.entries(data.data.results).map(([value, text]) => ({
                                        value,
                                        text,
                                    }));

                                callback(results);
                            } 

                            else if (data.data && data.data.message) {
                                console.error('An error occurred when performing the lookup: ', data.data.message);
                                callback();
                            }

                            else {
                                console.error('An error occurred when performing the lookup');
                                callback();
                            }
                        })
                        .catch((error) => {
                            console.error('An error occurred when performing the lookup: ', error);
                            callback();
                        });
                }
                : null

            this.ts = new TomSelect(el, {
                plugins: plugins,
                sortField: sortField,
                maxItems: maxItems,
                valueField: 'value',
                labelField: 'text',
                searchField: ['text'],
                create: this.allowsAdd,
                hidePlaceholder: this.multiple,
                load: load,
                onChange: (value) => {
                    el.tomselect.blur();
                },
                onFocus: () => {
                    if (this.multiple) return;

                    const wrapper = this.$el.parentElement;
                    if (wrapper && wrapper.classList.contains('meros-field-wrapper')) {
                        const input = wrapper.querySelector('.ts-control input');
                        const dataItem = wrapper.querySelector('.ts-control .item');

                        if (input && dataItem) {
                            this.tsDataItem = dataItem;
                            this.tsDataItemValue = dataItem.innerHTML;
                            dataItem.innerHTML = '';

                            setTimeout(() => {
                                input.setAttribute('placeholder', this.tsDataItemValue);
                            }, 10);
                        }
                    }
                },
                onBlur: () => {
                    if (this.tsDataItem) {
                        this.tsDataItem.innerHTML = this.tsDataItemValue;
                        this.tsDataItem = null;
                        this.tsDataItemValue = null;
                    }
                }
            });
        },

        resolveElement() {
            if (this.$el.tagName === 'SELECT') {
                return this.$el;
            }

            const select = this.$el.closest('.meros-field-wrapper')?.querySelector('select');
            return select || null;
        }
    };
};

export default mformsSelect;