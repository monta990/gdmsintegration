'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('public/js/config.js', 'utf8');
const template = fs.readFileSync('templates/config_form.html.twig', 'utf8');
assert.ok(template.includes("data-entity-switch-confirm=\"{{ __('Discard unsaved changes and switch entity?', 'gdmsintegration')|e('html_attr') }}\""));
assert.ok(!source.includes('Discard unsaved changes and switch entity?'), 'The confirmation text must come from the translated Twig data attribute.');

function createHarness(shouldConfirmDiscard) {
    const entitySelect = { value: '10' };
    const confirmationMessage = 'Mensaje traducido de prueba para cambiar de entidad';
    const configForm = {
        dataset: { entitySwitchConfirm: confirmationMessage },
        fields: [
            ['entities_id', '10'],
            ['chart_days', '60'],
            ['username', 'admin'],
            ['password', '']
        ],
        querySelector(selector) {
            return selector === '[name="entities_id"]' ? entitySelect : null;
        }
    };
    const handlers = {};
    const selectedEvents = [];
    const navigations = [];
    let confirmationCalls = 0;
    const confirmationMessages = [];

    const jQuery = (element) => ({
        on(eventName, callback) {
            handlers[eventName] = callback;
            return this;
        },
        val(value) {
            if (arguments.length > 0) {
                element.value = value;
                return this;
            }
            return element.value;
        },
        trigger(eventName) {
            selectedEvents.push(eventName);
            return this;
        }
    });

    class MockFormData {
        constructor(form) {
            this.values = form.fields.map(([name, value]) => [name, value]);
        }

        delete(name) {
            this.values = this.values.filter(([key]) => key !== name);
        }

        entries() {
            return this.values[Symbol.iterator]();
        }
    }

    const location = {
        href: 'https://glpi.example/plugins/gdmsintegration/config.php?entities_id=10',
        assign(url) {
            navigations.push(url);
        }
    };

    const window = {
        jQuery,
        location,
        confirm(message) {
            confirmationCalls++;
            confirmationMessages.push(message);
            return shouldConfirmDiscard;
        }
    };

    const document = {
        readyState: 'complete',
        getElementById(id) {
            return id === 'main-config-form' ? configForm : null;
        },
        querySelectorAll() {
            return [];
        }
    };

    vm.runInNewContext(source, {
        document,
        window,
        URL,
        FormData: MockFormData,
        location,
        setTimeout,
        fetch() {
            throw new Error('The import form should not be used in this test.');
        }
    });

    return {
        configForm,
        entitySelect,
        handlers,
        selectedEvents,
        navigations,
        confirmationMessages,
        get confirmationCalls() {
            return confirmationCalls;
        }
    };
}

{
    const harness = createHarness(false);
    harness.entitySelect.value = '20';
    harness.handlers.change();
    assert.equal(harness.confirmationCalls, 0, 'An untouched form must switch entity without a discard prompt.');
    assert.equal(harness.navigations.length, 1, 'An untouched form must navigate.');
    assert.equal(new URL(harness.navigations[0]).searchParams.get('entities_id'), '20');
}

{
    const harness = createHarness(false);
    harness.configForm.fields.find(([name]) => name === 'chart_days')[1] = '90';
    harness.entitySelect.value = '20';
    harness.handlers.change();
    assert.equal(harness.confirmationCalls, 1, 'A dirty form must request confirmation before switching entity.');
    assert.deepEqual(harness.confirmationMessages, ['Mensaje traducido de prueba para cambiar de entidad'], 'The confirmation must use the translated value rendered by Twig.');
    assert.equal(harness.entitySelect.value, '10', 'Cancelling must restore the originally loaded entity.');
    assert.deepEqual(harness.selectedEvents, ['change.select2'], 'Cancellation must refresh Select2 without re-running the navigation listener.');
    assert.equal(harness.navigations.length, 0, 'Cancelling must keep the administrator on the current page.');
}

{
    const harness = createHarness(true);
    harness.configForm.fields.find(([name]) => name === 'password')[1] = 'unsaved-secret';
    harness.entitySelect.value = '20';
    harness.handlers.change();
    assert.equal(harness.confirmationCalls, 1, 'A dirty credential edit must request confirmation.');
    assert.equal(harness.navigations.length, 1, 'Confirming discard must switch entity.');
    assert.equal(new URL(harness.navigations[0]).searchParams.get('entities_id'), '20');
}

process.stdout.write('PASS: configuration entity-navigation regression tests (3 scenarios)\n');
