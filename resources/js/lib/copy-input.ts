// Use the input inside the dialog so its focus trap doesn't steal the selection.
export async function copyInput(input: HTMLInputElement): Promise<boolean> {
    const value = input.value;

    if (!value || !input.isConnected) {
        return false;
    }

    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(value);

            return true;
        }
    } catch {
        // Some browsers expose the clipboard API but reject the write.
    }

    if (!input.isConnected || input.value !== value) {
        return false;
    }

    input.focus({ preventScroll: true });
    input.select();

    try {
        return (
            document.activeElement === input &&
            input.selectionStart === 0 &&
            input.selectionEnd === value.length &&
            document.execCommand('copy')
        );
    } catch {
        // Leave the full value selected for manual copying.
        return false;
    }
}
