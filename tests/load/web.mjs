// Twenty shops working at the same time. Usage: node tests/load/web.mjs http://127.0.0.1:8099
const base = process.argv[2] ?? 'http://127.0.0.1:8099';
if (!/^http:\/\/(127\.0\.0\.1|localhost)[:/]/.test(base)) throw new Error('Only for this computer.');
const PAGES = ['/notices', '/home', '/products', '/content', '/customers', '/leads', '/workspace/billing', '/analytics'];

async function signIn(n) {
    const jar = new Map();
    const send = async (method, path, body) => {
        const r = await fetch(`${base}/api${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', Origin: base, Referer: base, Cookie: [...jar].map(([k, v]) => `${k}=${v}`).join('; '), 'X-XSRF-TOKEN': decodeURIComponent(jar.get('XSRF-TOKEN') ?? ''), 'X-Tenant-Id': String(send.tenant ?? '') }, body: body && JSON.stringify(body) });
        for (const c of r.headers.getSetCookie()) { const [k, v] = c.split(';')[0].split(/=(.*)/s); jar.set(k, v); }
        return r;
    };
    await send('GET', '/options');
    const r = await send('POST', '/login', { email: `load${n}@example.com`, password: 'load-test-1' });
    if (!r.ok) throw new Error(`Sign-in ${r.status}: ${(await r.text()).slice(0, 200)}`);
    send.tenant = (await r.json()).tenants[0].id;
    return send;
}

const people = [];
for (let n = 1; n <= 20; n++) people.push(await signIn(n));
for (const at of [1, 5, 10, 20]) {
    const times = [];
    const bad = {};
    const end = Date.now() + 8000;
    const start = Date.now();
    await Promise.all(people.slice(0, at).map(async (send, p) => {
        // Below 300 requests a minute for each person, which is where the app starts to say no.
        for (let i = p; Date.now() < end && i - p < 60; i++) {
            const t = performance.now();
            const r = await send('GET', PAGES[i % PAGES.length]);
            await r.arrayBuffer();
            times.push(performance.now() - t);
            if (!r.ok) bad[r.status] = (bad[r.status] ?? 0) + 1;
        }
    }));
    const took = (Date.now() - start) / 1000;
    times.sort((a, b) => a - b);
    const pick = (q) => Math.round(times[Math.min(times.length - 1, Math.floor(q * times.length))]);
    console.log(`${String(at).padStart(2)} at once: ${times.length} requests, ${Math.round(times.length / took)} a second, half within ${pick(0.5)} ms, 95% within ${pick(0.95)} ms, slowest ${pick(1)} ms, errors ${JSON.stringify(bad)}`);
}
