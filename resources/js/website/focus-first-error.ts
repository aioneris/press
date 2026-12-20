/** After a refused form: take people to the first answer that needs a change. */
export function focusFirstError(form: HTMLElement | null) {
    // The errors are drawn after this call.
    window.setTimeout(() => form?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus(), 0);
}
