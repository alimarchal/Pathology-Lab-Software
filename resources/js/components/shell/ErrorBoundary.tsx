import { Component, type ErrorInfo, type ReactNode } from 'react';
import { ErrorView } from '@/components/shell/ErrorView';

interface State {
    failed: boolean;
}

/** Catches render errors anywhere below it and shows the 500 view instead of a blank screen. */
export class ErrorBoundary extends Component<{ children: ReactNode }, State> {
    state: State = { failed: false };

    static getDerivedStateFromError(): State {
        return { failed: true };
    }

    componentDidCatch(error: Error, info: ErrorInfo): void {
        console.error('Render error', error, info.componentStack);
    }

    render(): ReactNode {
        return this.state.failed ? <ErrorView status={500} /> : this.props.children;
    }
}
