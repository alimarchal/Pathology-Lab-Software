import { Head } from '@inertiajs/react';
import { Construction } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Card, EmptyState } from '@/components/ui';

export default function ComingSoon({ module }: { module: string }) {
    return (
        <AppLayout title={module}>
            <Head title={module} />
            <Card>
                <EmptyState icon={Construction} title={`${module} is on the way`} description="This module is planned in an upcoming phase of the build." />
            </Card>
        </AppLayout>
    );
}
