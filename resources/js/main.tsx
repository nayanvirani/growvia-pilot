import { QueryClientProvider } from '@tanstack/react-query';
import { lazy, StrictMode, Suspense } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import { isAdmin, queries } from './lib/api';
import { Crash, reloadAfterUpdate } from './lib/crash';

// Two separate apps: a tenant never downloads the super admin screens.
const App = isAdmin ? lazy(() => import('./admin/App')) : lazy(() => import('./tenant/App'));

reloadAfterUpdate();

createRoot(document.getElementById('root')!).render(
    <StrictMode>
        <QueryClientProvider client={queries}>
            <BrowserRouter basename={isAdmin ? '/admin' : '/'}>
                <Crash>
                    <Suspense fallback={null}>
                        <App />
                    </Suspense>
                </Crash>
            </BrowserRouter>
        </QueryClientProvider>
    </StrictMode>,
);
