/**
 * Keeps a customer phone field to what a phone number is (owner, 2026-11-30:
 * letters were accepted): digits and spaces, with a "+" allowed only first.
 * Mirrors App\Support\CameroonPhone::INPUT_PATTERN, which the server checks.
 */
export function sanitizePhoneInput(value: string): string {
    const leadingPlus = value.trimStart().startsWith('+');
    const digitsAndSpaces = value.replace(/[^0-9 ]/g, '');

    return (leadingPlus ? '+' : '') + digitsAndSpaces.replace(/^ +/, '');
}

/** Props that bring up the number pad on phones and tablets. */
export const phoneInputProps = { type: 'tel', inputMode: 'tel', autoComplete: 'tel' } as const;
