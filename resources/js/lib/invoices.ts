import type { Translate } from '@/composables/useTranslate';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import type { InvoiceImportResource } from '@/typefinder/resources';

/** The kinds of target an invoice can be put on, as the API's confirm route names them. */
export type TargetType = 'item' | 'line' | 'new_item' | 'one_off';

export type SplitChoice = 'equal' | 'income_share';

/** Everything the confirm form holds, as the person typed or chose it. */
export type ConfirmState = {
    month: string;
    amountText: string;
    currency: string;
    occurredOn: string;
    targetType: TargetType;
    itemId: string;
    lineId: string;
    name: string;
    /** A group id as text; `NO_GROUP` for none (a one-off line is then listed under Övrigt). */
    groupId: string;
    splitRule: SplitChoice;
    reopen: boolean;
    closeAgain: boolean;
    allowDuplicate: boolean;
    rememberSupplier: boolean;
};

/** The select needs a value for "no group". */
export const NO_GROUP = 'none';

const MONTH = /^[1-9]\d{3}-(0[1-9]|1[0-2])$/;

/** Whether a three-letter code is a currency the browser knows (ISO 4217), as the API's own check will be. */
export const isKnownCurrency = (code: string): boolean =>
    Intl.supportedValuesOf('currency').includes(code);

/** Whether the text is a month key, `YYYY-MM`. */
export const isMonthKey = (text: string): boolean => MONTH.test(text);

/**
 * Whether a month has not begun yet: both are `YYYY-MM`, so the text order is the calendar order. An invoice for such
 * a month cannot be confirmed until it begins (the API answers 422 `MonthInFuture`).
 */
export const isFutureMonth = (month: string, currentMonth: string): boolean =>
    isMonthKey(month) && month > currentMonth;

/** Whether an import is still waiting for the AI, and so is worth asking about again. */
export const isPending = (
    invoice: Pick<InvoiceImportResource, 'status'>,
): boolean => invoice.status === 'queued';

/** Whether any of the imports is still waiting for the AI. */
export const anyPending = (
    imports: Pick<InvoiceImportResource, 'status'>[],
): boolean => imports.some(isPending);

/** Whether the import can still be thrown away: everything but a confirmed or an already discarded one. */
export const canDiscard = (
    invoice: Pick<InvoiceImportResource, 'status'>,
): boolean => invoice.status !== 'confirmed' && invoice.status !== 'discarded';

/** The badge variant of a status. */
export function statusVariant(
    status: InvoiceImportResource['status'],
): 'default' | 'secondary' | 'destructive' | 'outline' {
    switch (status) {
        case 'extracted':
            return 'default';
        case 'failed':
            return 'destructive';
        case 'confirmed':
            return 'secondary';
        default:
            return 'outline';
    }
}

/** The label of a status. */
export function statusLabel(
    status: InvoiceImportResource['status'],
    t: Translate,
): string {
    switch (status) {
        case 'queued':
            return t('Being read');
        case 'extracted':
            return t('Ready for review');
        case 'failed':
            return t('Could not be read');
        case 'confirmed':
            return t('Confirmed');
        default:
            return t('Discarded');
    }
}

/** What a flag of the AI's answer means to a person, in words. An unknown flag is shown as it is. */
export function flagMessage(flag: string, t: Translate): string {
    switch (flag) {
        case 'total_missing':
            return t('No total could be read. Enter the amount.');
        case 'total_not_positive':
            return t(
                'The total that was read is not above zero, so it was left out.',
            );
        case 'currency_unknown':
            return t('The currency could not be read, so no amount was kept.');
        case 'date_out_of_range':
            return t(
                'A date was not a real date of these years and was left out.',
            );
        case 'amount_ambiguous':
            return t(
                'An amount could be read in more than one way and was left out.',
            );
        case 'period_reversed':
            return t('The period ends before it starts, so it was left out.');
        case 'due_before_issue':
            return t(
                'The due date is before the issue date, so it was left out.',
            );
        default:
            return flag;
    }
}

/** The label of a document type; an unknown type is shown as it is. */
export function documentTypeLabel(type: string, t: Translate): string {
    switch (type) {
        case 'invoice':
            return t('Invoice');
        case 'credit_note':
            return t('Credit note');
        case 'reminder':
            return t('Reminder');
        case 'other':
            return t('Other document');
        default:
            return type;
    }
}

/** A size limit in kilobytes as the API words it: "10 MB" when it is whole megabytes, else "500 KB". */
export const limitLabel = (kb: number): string =>
    kb % 1024 === 0 ? `${kb / 1024} MB` : `${kb} KB`;

/**
 * What is wrong with a batch of files that can be seen before sending it: too many, and each that is not a PDF by its
 * name or type, is empty or is too large. The API checks the bytes themselves and has the last word.
 */
export function uploadProblems(
    files: Pick<File, 'name' | 'size' | 'type'>[],
    limits: { maxFiles: number; maxFileKb: number },
    t: Translate,
): string[] {
    if (files.length > limits.maxFiles) {
        return [
            t('At most :count invoices can be uploaded at a time.', {
                count: limits.maxFiles,
            }),
        ];
    }

    const problems: string[] = [];

    for (const file of files) {
        if (
            file.type !== 'application/pdf' &&
            !file.name.toLowerCase().endsWith('.pdf')
        ) {
            problems.push(t('":file" is not a PDF.', { file: file.name }));
        } else if (file.size === 0) {
            problems.push(t('":file" is empty.', { file: file.name }));
        } else if (file.size > limits.maxFileKb * 1024) {
            problems.push(
                t('":file" is larger than :size.', {
                    file: file.name,
                    size: limitLabel(limits.maxFileKb),
                }),
            );
        }
    }

    return problems;
}

export type ConfirmBody = {
    month: string;
    amount_minor: number;
    currency: string;
    occurred_on?: string;
    target: Record<string, number | string>;
    reopen: boolean;
    close_again: boolean;
    allow_duplicate: boolean;
    remember_supplier: boolean;
};

/**
 * What the form holds, as the body of the confirm route, or the mistakes that can be seen without asking the API,
 * keyed by the field they belong to. The API still has the last word on everything.
 *
 * Whole numbers go out as numbers, the amount in minor units through `parseMoneyInput` (string work, no floats). A
 * day that was left empty is left out, `close_again` is only sent with `reopen` and a one-off without a group names
 * none.
 */
export function confirmBody(
    state: ConfirmState,
    t: Translate,
): { body: ConfirmBody } | { errors: Record<string, string> } {
    const errors: Record<string, string> = {};
    const currency = state.currency.trim().toUpperCase();
    const month = state.month.trim();

    if (!isMonthKey(month)) {
        errors.month = t('Enter the month as year and month, like 2026-11.');
    }

    const shaped = /^[A-Z]{3}$/.test(currency);
    const known = shaped && isKnownCurrency(currency);

    if (!shaped) {
        errors.currency = t('Enter a three-letter currency code.');
    } else if (!known) {
        errors.currency = t('":currency" is not a currency code.', {
            currency,
        });
    }

    const amount = known ? parseMoneyInput(state.amountText, currency) : null;

    // An amount cannot be read without a currency it can be checked against, so only a known one asks for decimals.
    if (known && (state.amountText.trim() === '' || amount === null)) {
        errors.amount_minor = t(
            'Enter an amount like 1 234,50, with at most the decimals the currency has.',
        );
    }

    if (!shaped && state.amountText.trim() === '') {
        errors.amount_minor = t(
            'Enter an amount like 1 234,50, with at most the decimals the currency has.',
        );
    }

    const target: Record<string, number | string> = { type: state.targetType };

    if (state.targetType === 'item') {
        if (state.itemId === '') {
            errors.target = t('Choose the cost the invoice belongs to.');
        } else {
            target.item_id = Number(state.itemId);
        }
    } else if (state.targetType === 'line') {
        if (state.lineId === '') {
            errors.target = t('Choose the line of the month.');
        } else {
            target.line_id = Number(state.lineId);
        }
    } else {
        if (state.name.trim() === '') {
            errors['target.name'] = t('Enter a name.');
        }

        target.name = state.name.trim();
        target.split_rule = state.splitRule;

        if (state.targetType === 'new_item') {
            if (state.groupId === NO_GROUP || state.groupId === '') {
                errors['target.cost_group_id'] = t('Choose a group.');
            } else {
                target.cost_group_id = Number(state.groupId);
            }
        } else if (state.groupId !== NO_GROUP && state.groupId !== '') {
            target.cost_group_id = Number(state.groupId);
        }
    }

    if (Object.keys(errors).length > 0 || amount === null) {
        return { errors };
    }

    return {
        body: {
            month,
            amount_minor: amount,
            currency,
            ...(state.occurredOn === ''
                ? {}
                : { occurred_on: state.occurredOn }),
            target,
            reopen: state.reopen,
            close_again: state.reopen && state.closeAgain,
            allow_duplicate: state.allowDuplicate,
            remember_supplier: state.rememberSupplier,
        },
    };
}
