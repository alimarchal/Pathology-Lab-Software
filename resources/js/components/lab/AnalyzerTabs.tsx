import { SubNav } from '@/components/admin/kit';
import { useI18n } from '@/lib/i18n';

/** Analyzer section switch: results waiting for review, and the raw message log. */
export function AnalyzerTabs() {
    const { t } = useI18n();
    return (
        <SubNav
            label={t('nav.i.analyzer')}
            items={[
                { href: '/lab/analyzer/queue', label: t('nav.i.analyzer'), perm: 'analyzer.view' },
                { href: '/lab/analyzer/messages', label: t('lab.analyzer.messages'), perm: 'analyzer.view' },
            ]}
        />
    );
}
