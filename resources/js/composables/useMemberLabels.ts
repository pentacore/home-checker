import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { Contribution, ContributionLine } from '@/lib/members';
import type { ContributionKind, MemberRole } from '@/typefinder/enums';

/** The words for the role of a member and for what they contribute. */
export function useMemberLabels(): {
    roleLabel: (role: MemberRole) => string;
    kindLabel: (kind: ContributionKind) => string;
    contributionText: (contribution: Contribution | null) => string;
    lineText: (line: ContributionLine) => string;
} {
    const { t } = useTranslate();

    const roleLabel = (role: MemberRole): string =>
        role === 'manager' ? t('Manager') : t('Contributor');

    const kindLabel = (kind: ContributionKind): string =>
        ({
            share: t('Share of the costs'),
            fixed: t('Fixed amount'),
            none: t('Does not contribute'),
        })[kind];

    const contributionText = (contribution: Contribution | null): string =>
        contribution?.amount
            ? t(':amount a month', { amount: formatMoney(contribution.amount) })
            : kindLabel(contribution?.kind ?? 'none');

    const lineText = ({ contribution, from }: ContributionLine): string => {
        const text = contributionText(contribution);

        return from === null
            ? text
            : t(':contribution from :month', {
                  contribution: text,
                  month: formatMonth(from),
              });
    };

    return { roleLabel, kindLabel, contributionText, lineText };
}
