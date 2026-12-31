export const METHODS: [string, string][] = [['upi', 'UPI'], ['bank_transfer', 'Bank transfer'], ['cash', 'Cash'], ['cheque', 'Cheque'], ['card', 'Card'], ['other', 'Other'], ['complimentary', 'Complimentary (free)']];
export const method = (key: string) => METHODS.find(([k]) => k === key)?.[1] ?? key;
