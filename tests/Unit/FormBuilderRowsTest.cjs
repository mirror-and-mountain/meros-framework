const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function createBuilder() {
    const factories = {};
    const listeners = {};
    const context = {
        document: { addEventListener(name, callback) { listeners[name] = callback; } },
        Alpine: { directive() {}, data(name, factory) { factories[name] = factory; } },
        window: {},
    };
    const bundle = path.join(__dirname, '../../src/resources/assets/wordpress/build/mforms/index.js');
    vm.runInNewContext(readFileSync(bundle, 'utf8'), context);
    listeners['alpine:init']();
    return factories.mformsBuilder();
}

function fixture() {
    const builder = createBuilder();
    const root = {
        dataset: { fieldRowPositions: JSON.stringify({ text: 1, pair: 2, textarea: 3, repeater: 3, 'custom-field': 2 }) },
    };
    const rows = [];
    builder.getRows = () => rows;
    builder.getFields = row => row.fields;
    const row = id => {
        const result = { id, fields: [] };
        rows.push(result);
        return result;
    };
    const field = (parent, id, type, locked = false) => {
        const result = {
            id,
            dataset: { moveLocked: locked ? '1' : '0' },
            closest(selector) {
                if (selector === '.mforms-row') return parent;
                if (selector === '[data-field-row-positions]') return root;
            },
            querySelectorAll() { return [control]; },
        };
        const control = {
            value: type,
            closest(selector) {
                return selector === '[data-form-field-component]' ? result : null;
            },
        };
        parent.fields.push(result);
        return { card: result, control };
    };
    const zone = target => ({
        dataset: { targetRow: target.id },
        closest: () => root,
        style: {},
    });
    return { builder, root, row, field, zone };
}

test('drop destinations use occupied positions, including exact fits and full-width fields', () => {
    const { builder, row, field, zone } = fixture();
    const sourceRow = row('source');
    const targetRow = row('target');
    const { card: source, control } = field(sourceRow, 'source-field', 'text');
    field(targetRow, 'target-field', 'pair');
    const target = zone(targetRow);
    builder.draggedComponentId = source.id;
    builder.draggedComponentType = 'field';

    assert.equal(builder.canDropOnField(target), true);
    control.value = 'textarea';
    assert.equal(builder.canDropOnField(target), false);
    control.value = 'repeater';
    assert.equal(builder.canDropOnField(target), false);
    control.value = 'custom_field';
    assert.equal(builder.canDropOnField(target), false);
    assert.equal(builder.canDropOnField(zone(sourceRow)), true);
    source.dataset.moveLocked = '1';
    assert.equal(builder.canDropOnField(target), false);
});

test('drop zones hide invalid destinations for full rows and full-width targets', () => {
    const { builder, root, row, field, zone } = fixture();
    const sourceRow = row('source');
    const fullRow = row('full');
    const wideRow = row('wide');
    const { card } = field(sourceRow, 'source-field', 'text');
    for (let i = 0; i < 3; i++) field(fullRow, `text-${i}`, 'text');
    field(wideRow, 'wide-field', 'repeater');
    const zones = [zone(sourceRow), zone(fullRow), zone(wideRow)];
    root.querySelectorAll = selector => selector === '.mforms-field-drop-zone' ? zones : [];
    builder.draggedComponentId = card.id;
    builder.draggedComponentType = 'field';
    builder.showDropZones(root);

    assert.deepEqual(zones.map(item => item.style.pointerEvents), ['auto', 'none', 'none']);
});
