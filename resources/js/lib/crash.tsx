import { Component, type ReactNode } from 'react';
import { Button } from './ui';

const KEY = 'reloaded-at';

/** After an update the files of an open page are gone. Loading the page again gets the new ones, at most once a minute. */
export function reloadAfterUpdate() {
    window.addEventListener('vite:preloadError', () => {
        if (Date.now() - Number(sessionStorage.getItem(KEY) ?? 0) < 60_000) return;
        sessionStorage.setItem(KEY, String(Date.now()));
        location.reload();
    });
}

/** Shows a way out instead of an empty screen when a page cannot be drawn. */
export class Crash extends Component<{ children: ReactNode }, { failed: boolean }> {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    render() {
        if (!this.state.failed) return this.props.children;
        return (
            <main role="alert" className="mx-auto flex max-w-md flex-col items-start gap-4 px-5 py-20">
                <h1 className="text-navy text-2xl font-bold">This page could not be shown</h1>
                <p>Your saved work is safe. Load the page again. If it keeps happening, check your internet connection or come back in a few minutes.</p>
                <Button kind="main" onClick={() => location.reload()}>Load again</Button>
            </main>
        );
    }
}
