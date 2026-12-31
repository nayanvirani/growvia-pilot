import { useState, type FormEvent } from 'react';

type Value = string | boolean;

/** Form values plus the props an input needs. Errors come from useSend, keyed like the server's fields. */
export function useForm<T extends Record<string, any>>(initial: T, errors: Record<string, string> = {}) {
    const [values, setValues] = useState(initial);
    const set = <K extends keyof T>(key: K, value: T[K]) => setValues((v) => ({ ...v, [key]: value }));
    return {
        values,
        set,
        setValues,
        /** Props for Field, Area, Select and Check. */
        at: (key: keyof T & string) => ({ name: key, value: values[key] as Value, onValue: (v: any) => set(key, v), error: errors[key] }),
        submit: (go: (values: T) => void) => (e: FormEvent) => {
            e.preventDefault();
            go(values);
        },
    };
}

export const lines = (v: string) => v.split(/[\n,]/).map((x) => x.trim()).filter(Boolean);
