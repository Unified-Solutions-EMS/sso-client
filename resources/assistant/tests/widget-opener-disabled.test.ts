import { afterAll, beforeAll, expect, it, vi } from 'vitest';
import { addOpener, addScript, mockProxy, wait } from './opener-page';

beforeAll(() => {
    vi.useFakeTimers();
});

afterAll(() => {
    vi.useRealTimers();
});

it("leaves the app's button hidden and untouched for a person the Assistant is not available to", async () => {
    mockProxy({ enabled: false });
    const opener = addOpener({ badge: true });
    addScript();

    await import('../src/index');
    await wait(2000);

    expect(opener.hidden).toBe(true);
    expect(opener.hasAttribute('aria-controls')).toBe(false);
    expect(document.querySelector('unified-assistant')).toBeNull();
    expect(document.documentElement.hasAttribute('data-unified-assistant')).toBe(false);

    opener.click();
    window.UnifiedAssistant!.open();
    expect(document.querySelector('unified-assistant')).toBeNull();
});
