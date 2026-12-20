import type { KeyboardEvent } from 'react';

/**
 * Arrow keys, Home and End move between the options of a group of buttons
 * that act as tabs or radio buttons, as people using a keyboard expect.
 * Put it on the group; only the chosen option is in the tab order.
 */
export function moveWithArrowKeys(event: KeyboardEvent<HTMLElement>) {
    const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1, Home: -Infinity, End: Infinity }[event.key];

    if (step === undefined) {
        return;
    }

    const options = Array.from(event.currentTarget.querySelectorAll<HTMLButtonElement>('[role="tab"], [role="radio"]')).filter(
        (option) => !option.disabled,
    );
    const current = options.indexOf(document.activeElement as HTMLButtonElement);

    if (current === -1) {
        return;
    }

    event.preventDefault();

    const next = step === -Infinity ? 0 : step === Infinity ? options.length - 1 : (current + step + options.length) % options.length;
    options[next].focus();
    options[next].click();
}
