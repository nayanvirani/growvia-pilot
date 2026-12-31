import { QueryClientProvider } from '@tanstack/react-query';
import { lazy, StrictMode, Suspense } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import { isAdmin, queries } from './lib/api';

// Two separate apps: a tenant never downloads the super admin screens.
const App = isAdmin ? lazy(() => import('./admin/App')) : lazy(() => import('./tenant/App'));

createRoot(document.getElementById('root')!).render(
    <StrictMode>
        <QueryClientProvider client={queries}>
            <BrowserRouter basename={isAdmin ? '/admin' : '/'}>
                <Suspense fallback={null}>
                    <App />
                </Suspense>
            </BrowserRouter>
        </QueryClientProvider>
    </StrictMode>,
);
