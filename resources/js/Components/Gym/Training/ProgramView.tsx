import { date } from '@/lib/format';
import { GOALS, prescription, type Program } from './trainingLabels';

/** A program version as it reads (the file's program tab and the printed page): its days, each with its exercises. */
export default function ProgramView({ program }: { program: Program }) {
    return (
        <div className="space-y-4">
            {(program.title || program.goal || program.starts_on) && (
                <div className="text-sm">
                    {program.title && <p className="font-medium text-ink">{program.title}</p>}
                    <p className="text-muted">
                        {program.goal && (GOALS[program.goal] ?? program.goal)}
                        {program.starts_on && <>{program.goal ? ' · ' : ''}من <span className="num">{date(program.starts_on)}</span></>}
                        {program.ends_on && <> إلى <span className="num">{date(program.ends_on)}</span></>}
                    </p>
                </div>
            )}
            <ol className="grid gap-3 md:grid-cols-2 print:grid-cols-1">
                {program.days.map((day, i) => (
                    <li key={i} className="break-inside-avoid rounded-[12px] border border-line p-3">
                        <p className="font-medium">
                            {day.name || `اليوم ${i + 1}`}
                            {day.focus && <span className="text-sm font-normal text-muted"> · {day.focus}</span>}
                        </p>
                        {day.exercises.length > 0 ? (
                            <ol className="mt-2 space-y-1.5 text-sm">
                                {day.exercises.map((e, j) => (
                                    <li key={j} className="flex flex-wrap items-baseline justify-between gap-x-3 border-t border-line pt-1.5 first:border-0 first:pt-0">
                                        <span>{e.name}</span>
                                        <span className="text-xs text-muted"><bdi className="num">{prescription(e)}</bdi></span>
                                        {e.notes && <span className="w-full text-xs text-muted">{e.notes}</span>}
                                    </li>
                                ))}
                            </ol>
                        ) : (
                            <p className="mt-1 text-xs text-muted">بلا تمارين</p>
                        )}
                    </li>
                ))}
            </ol>
            {program.instructions && (
                <div className="rounded-[12px] bg-canvas p-3">
                    <p className="mb-1 text-sm font-medium">التعليمات</p>
                    <p className="whitespace-pre-line text-sm">{program.instructions}</p>
                </div>
            )}
        </div>
    );
}
