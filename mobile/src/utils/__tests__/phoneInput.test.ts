import { test } from 'node:test';
import assert from 'node:assert/strict';
import { sanitizePhoneInput } from '../phoneInput';

test('letters and symbols never make it into a phone number', () => {
    assert.equal(sanitizePhoneInput('677abc440670'), '677440670');
    assert.equal(sanitizePhoneInput('677-44-06-70'), '677440670');
    assert.equal(sanitizePhoneInput('*#677'), '677');
});

test('digits, spaces and a leading plus are kept', () => {
    assert.equal(sanitizePhoneInput('677 44 06 70'), '677 44 06 70');
    assert.equal(sanitizePhoneInput('+237 677 44 06 70'), '+237 677 44 06 70');
});

test('a plus is only allowed first', () => {
    assert.equal(sanitizePhoneInput('677+440'), '677440');
    assert.equal(sanitizePhoneInput(' +237'), '+237');
});
