/**
 * The team is trainers and nutritionists (`Trainer::ROLES`). Lists that pick a person for a job offer the right
 * role: nutrition packages a nutritionist, training packages and classes a trainer. A record without a role reads as
 * a trainer (the default), and the person already chosen stays in the list, so an older record never loses its value.
 */
export type TeamRole = 'trainer' | 'nutritionist';

export interface TeamOption {
    id: number;
    name: string;
    role?: TeamRole | string | null;
}

export const roleForService = (service: string | null | undefined): TeamRole => (service === 'nutrition' ? 'nutritionist' : 'trainer');

export const roleOf = (person: TeamOption): TeamRole => (person.role === 'nutritionist' ? 'nutritionist' : 'trainer');

export function teamFor<T extends TeamOption>(people: T[], role: TeamRole, keep?: number | string | null): T[] {
    return people.filter((p) => roleOf(p) === role || (keep !== null && keep !== undefined && keep !== '' && String(p.id) === String(keep)));
}
