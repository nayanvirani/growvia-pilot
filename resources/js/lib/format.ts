const date = (v: string) => new Date(/^\d{4}-\d{2}-\d{2}$/.test(v) ? `${v}T00:00` : v);
const fmt = (o: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat('en-GB', o);

/** "5 Jan 2027". Dates that end a cycle pass the shop's time zone. */
export const day = (v?: string | null, timeZone?: string) => (v ? fmt({ day: 'numeric', month: 'short', year: 'numeric', timeZone }).format(date(v)) : '');

/** "Today, 09:40" */
export function when(v?: string | null): string {
    if (!v) return '';
    const d = date(v);
    const days = Math.round((new Date(d).setHours(0, 0, 0, 0) - new Date().setHours(0, 0, 0, 0)) / 864e5);
    const name = days === 0 ? 'Today' : days === -1 ? 'Yesterday' : days === 1 ? 'Tomorrow' : fmt({ day: 'numeric', month: 'short', ...(d.getFullYear() === new Date().getFullYear() ? {} : { year: 'numeric' }) }).format(d);
    return `${name}, ${fmt({ hour: '2-digit', minute: '2-digit' }).format(d)}`;
}

export const number = (n?: number | string | null) => Number(n ?? 0).toLocaleString('en-IN');

export function money(value?: number | string | null, currency?: string | null): string {
    if (value === null || value === undefined || value === '') return '';
    try {
        return Number(value).toLocaleString('en-IN', { style: 'currency', currency: currency || 'INR', maximumFractionDigits: Number(value) % 1 ? 2 : 0 });
    } catch {
        return `${value} ${currency}`;
    }
}

export const many = (n: number, one: string, more = `${one}s`) => `${number(n)} ${n === 1 ? one : more}`;

/** For <input type="datetime-local">, in the time zone of this device. */
export function forInput(v?: string | null): string {
    if (!v) return '';
    const d = date(v);
    return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
}
export const fromInput = (v: string) => (v ? new Date(v).toISOString() : null);

export const sentence = (v: string) => v.charAt(0).toUpperCase() + v.slice(1).replaceAll('_', ' ').replaceAll('.', ' ');
