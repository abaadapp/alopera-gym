import { Sparkles } from 'lucide-react';
import { usePage } from '@inertiajs/react';
import SiteLayout, { type SiteInfo } from '@/Layouts/SiteLayout';
import { jobTitle, teamInitial, teamTags } from '@/Components/Site/Sections/System';
import { useT } from '@/lib/i18n';
import type { SiteChrome, TeamGroupFeed, TrainerFeed } from '@/types/site';
import { PageHero } from './Plans';

export type TrainerData = TrainerFeed;

export function TrainerCard({ trainer, compact = false }: { trainer: TrainerData; compact?: boolean }) {
    const tint = trainer.color || 'var(--brand)';
    const title = jobTitle(trainer);
    const tags = teamTags(trainer);
    return (
        <article className="overflow-hidden rounded-3xl border border-line bg-white text-center shadow-sm">
            <div className="relative aspect-square overflow-hidden" style={{ background: `color-mix(in oklab, ${tint} 14%, white)` }}>
                {trainer.photo_url ? (
                    <img src={trainer.photo_url} alt={trainer.name} loading="lazy" decoding="async" width={400} height={400} className="size-full object-contain" />
                ) : (
                    // No photo: her initial on a plain tint, never a stand-in picture of a person.
                    <div className="grid size-full place-items-center" aria-hidden data-placeholder="initial">
                        <span className="grid size-24 place-items-center rounded-full bg-white/80 font-display text-4xl" style={{ color: tint }}>
                            {teamInitial(trainer.name)}
                        </span>
                    </div>
                )}
            </div>
            <div className="p-5">
                <h3 className="font-display text-lg font-semibold">{trainer.name}</h3>
                {title && <p className="mt-0.5 text-sm text-brand-700">{title}</p>}
                {tags.length > 0 && (
                    <div className="mt-2 flex flex-wrap justify-center gap-1.5">
                        {tags.slice(0, compact ? 3 : 8).map((s) => (
                            <span key={s} className="rounded-full bg-brand-50 px-2.5 py-0.5 text-xs text-brand-700">{s}</span>
                        ))}
                    </div>
                )}
                {!compact && trainer.bio && <p className="mt-3 text-sm leading-7 whitespace-pre-line text-muted">{trainer.bio}</p>}
            </div>
        </article>
    );
}

/** The default group headings when the site's team section has none to give. */
const DEFAULT_LABELS: Record<string, string> = { trainer: 'المدربات', nutritionist: 'أخصائيات التغذية' };

export default function Trainers({ site, seo, groups }: { site: SiteInfo; seo: { title: string }; groups: TeamGroupFeed[] }) {
    const t = useT();
    const labels = usePage<{ chrome?: SiteChrome }>().props.chrome?.team_labels;
    const shown = (groups ?? []).filter((g) => g.trainers.length > 0);
    const label = (role: string) => labels?.[role] ?? t(DEFAULT_LABELS[role] ?? '');
    return (
        <SiteLayout site={site} seoTitle={seo.title}>
            <PageHero page="trainers" title={t('فريق التدريب والتغذية')} icon={<Sparkles className="size-6" />} />
            <section className="mx-auto max-w-6xl space-y-12 px-4 py-12">
                {shown.length === 0 ? (
                    <p className="py-16 text-center text-muted">{t('لا يوجد مدربون معروضون حاليًا.')}</p>
                ) : (
                    shown.map((g) => (
                        <div key={g.role} data-team-group={g.role}>
                            {shown.length > 1 && label(g.role) && <h2 className="mb-6 font-display text-xl font-semibold sm:text-2xl">{label(g.role)}</h2>}
                            <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
                                {g.trainers.map((person) => <TrainerCard key={person.id} trainer={person} />)}
                            </div>
                        </div>
                    ))
                )}
            </section>
        </SiteLayout>
    );
}
