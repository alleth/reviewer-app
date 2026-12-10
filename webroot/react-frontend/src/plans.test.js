import { PLANS, COMPARISON } from './plans';

const BUILT_FEATURES = ['Full reviewer access', 'Practice exams'];
const COMING_SOON_FEATURES = ['Progress tracking', 'Mock exams', 'Content updates'];

describe('plans feature availability metadata', () => {
    it('defines every plan feature with a label and boolean comingSoon flag', () => {
        for (const plan of PLANS) {
            expect(plan.features.length).toBeGreaterThan(0);
            for (const feature of plan.features) {
                expect(typeof feature.label).toBe('string');
                expect(typeof feature.comingSoon).toBe('boolean');
            }
        }
    });

    it('keeps already-built features without Coming Soon labels', () => {
        for (const label of BUILT_FEATURES) {
            const matchingPlanFeatures = PLANS.flatMap((p) => p.features).filter((f) => f.label === label);
            expect(matchingPlanFeatures.length).toBeGreaterThan(0);
            for (const f of matchingPlanFeatures) {
                expect(f.comingSoon).toBe(false);
            }

            const row = COMPARISON.find((r) => r.label === label);
            expect(row).toBeDefined();
            expect(row.comingSoon).toBe(false);
        }
    });

    it('marks unbuilt features as Coming Soon in both PLANS and COMPARISON', () => {
        for (const label of COMING_SOON_FEATURES) {
            const matchingPlanFeatures = PLANS.flatMap((p) => p.features).filter((f) => f.label === label);
            expect(matchingPlanFeatures.length).toBeGreaterThan(0);
            for (const f of matchingPlanFeatures) {
                expect(f.comingSoon).toBe(true);
            }

            const row = COMPARISON.find((r) => r.label === label);
            expect(row).toBeDefined();
            expect(row.comingSoon).toBe(true);
        }
    });

    it('keeps plan feature comingSoon flags consistent with COMPARISON rows', () => {
        const byLabel = new Map(COMPARISON.map((row) => [row.label, row.comingSoon]));
        const sharedFeatures = PLANS.flatMap((plan) => plan.features).filter((f) => byLabel.has(f.label));
        expect(sharedFeatures.length).toBeGreaterThan(0);
        for (const feature of sharedFeatures) {
            expect(feature.comingSoon).toBe(byLabel.get(feature.label));
        }
    });

    it('does not mark 90-day summary copy or Access period as Coming Soon', () => {
        const ninetyDay = PLANS.find((p) => p.id === '90-day');
        expect(ninetyDay).toBeDefined();
        for (const feature of ninetyDay.features) {
            expect(feature.comingSoon).toBe(false);
        }

        const accessPeriod = COMPARISON.find((r) => r.label === 'Access period');
        expect(accessPeriod).toBeDefined();
        expect(accessPeriod.comingSoon).toBe(false);
    });
});
