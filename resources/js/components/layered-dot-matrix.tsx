import type { DotMatrixAnimation } from '@/components/dot-matrix';
import { DotMatrix } from '@/components/dot-matrix';
import { cn } from '@/lib/utils';

export function LayeredDotMatrix({
    className,
    cellSize = 6,
    animation = 'orbit',
}: {
    className?: string;
    cellSize?: number;
    animation?: DotMatrixAnimation;
}) {
    return (
        <div
            aria-hidden="true"
            className={cn(
                'pointer-events-none relative size-full overflow-hidden',
                className,
            )}
            style={{
                background:
                    'linear-gradient(135deg, #ffd8b0, #f7905e 55%, #e2534e)',
            }}
        >
            <DotMatrix
                className="absolute inset-0"
                cellSize={cellSize}
                animation={animation}
            />
            <div className="grainy absolute inset-0 mix-blend-overlay [--grain-opacity:0.7]" />
        </div>
    );
}
