/**
 * Keeps a customer phone field to what a phone number is (owner, 2026-11-30:
 * letters were accepted): digits and spaces, with a "+" allowed only first.
 * Mirrors App\Support\CameroonPhone::INPUT_PATTERN on the server.
 */
export function sanitizePhoneInput(value: string): string {
    const leadingPlus = value.trimStart().startsWith('+');
    const digitsAndSpaces = value.replace(/[^0-9 ]/g, '');

    return (leadingPlus ? '+' : '') + digitsAndSpaces.replace(/^ +/, '');
}
