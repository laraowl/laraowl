// node --experimental-strip-types --test tests/copy-input.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import { copyInput } from '../resources/js/lib/copy-input.ts';

const token = 'synthetic-' + 'long-value-'.repeat(8);

function fixture(t, writeText, result = true) {
    const events = [];
    const field = {
        isConnected: true,
        value: token,
        focus() {
            document.activeElement = this;
        },
        select() {
            this.selectionStart = 0;
            this.selectionEnd = this.value.length;
        },
    };
    const doc = {
        execCommand(command) {
            events.push([
                command,
                this.activeElement.value.slice(
                    field.selectionStart,
                    field.selectionEnd,
                ),
            ]);

            return result;
        },
    };

    for (const [name, value] of Object.entries({
        navigator: { clipboard: writeText && { writeText } },
        document: doc,
    })) {
        const original = Object.getOwnPropertyDescriptor(globalThis, name);
        Object.defineProperty(globalThis, name, { configurable: true, value });
        t.after(() => {
            if (original) {
                Object.defineProperty(globalThis, name, original);
            } else {
                delete globalThis[name];
            }
        });
    }

    return { field, events, doc };
}

test('first click writes the entire key once without a fallback', async (t) => {
    const writes = [];
    const { field, events } = fixture(t, async (text) => writes.push(text));
    const pending = copyInput(field);
    assert.deepEqual(writes, [token]);
    assert.equal(await pending, true);
    assert.deepEqual(events, []);
});

const denied = async () => {
    throw new Error('denied');
};

for (const [name, writeText] of [
    ['missing', undefined],
    ['denied', denied],
]) {
    test(
        'copies the full selection on the same click when clipboard access is ' +
            name,
        async (t) => {
            const { field, events } = fixture(t, writeText);
            assert.equal(await copyInput(field), true);
            assert.deepEqual(events, [['copy', token]]);
        },
    );
}

test('leaves the key selected and reports failure when both methods fail', async (t) => {
    const { field, doc } = fixture(t, denied, false);
    assert.equal(await copyInput(field), false);
    assert.equal(doc.activeElement, field);
    assert.deepEqual(
        [field.selectionStart, field.selectionEnd],
        [0, token.length],
    );
    delete doc.execCommand;
    assert.equal(await copyInput(field), false);
});

test('never copies an unrelated selection or a partial key', async (t) => {
    const { field, events } = fixture(t);
    field.select = () => {
        field.selectionStart = 1;
        field.selectionEnd = token.length;
    };
    assert.equal(await copyInput(field), false);
    assert.deepEqual(events, []);
});

test('ignores a late rejection after closing or replacing the key', async (t) => {
    const { field, events } = fixture(t, denied);
    const closing = copyInput(field);
    field.isConnected = false;
    assert.equal(await closing, false);
    field.isConnected = true;
    const changing = copyInput(field);
    field.value = 'new-value';
    assert.equal(await changing, false);
    assert.deepEqual(events, []);
});
