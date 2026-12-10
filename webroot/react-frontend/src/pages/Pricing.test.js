import React from 'react';
import { render, screen, within } from '@testing-library/react';
import Pricing from './Pricing';
import DashboardPlans from './DashboardPlans';

jest.mock('react-router-dom', () => ({
    Link: ({ to, children, ...rest }) => <a href={to} {...rest}>{children}</a>,
}), { virtual: true });

jest.mock('../api', () => ({
    startCheckout: jest.fn(),
}));

jest.mock('./LoginPage', () => function MockLoginPage() {
    return null;
});

function getFeatureList(planName) {
    return screen.getByRole('list', { name: `${planName} features` });
}

describe('Pricing page Coming Soon labels', () => {
    it('labels unbuilt features as Coming Soon on plan cards without tagging built features', () => {
        render(<Pricing />);

        const sevenItems = within(getFeatureList('7-Day Access')).getAllByRole('listitem');
        expect(sevenItems.find((li) => /Full reviewer access/i.test(li.textContent))).not.toHaveTextContent(/Coming Soon/i);
        expect(sevenItems.find((li) => /Practice exams/i.test(li.textContent))).not.toHaveTextContent(/Coming Soon/i);
        expect(sevenItems.find((li) => /Progress tracking/i.test(li.textContent))).toHaveTextContent(/Coming Soon/i);

        const thirtyItems = within(getFeatureList('30-Day Access')).getAllByRole('listitem');
        expect(thirtyItems.find((li) => /Full reviewer access/i.test(li.textContent))).not.toHaveTextContent(/Coming Soon/i);
        expect(thirtyItems.find((li) => /Practice exams/i.test(li.textContent))).not.toHaveTextContent(/Coming Soon/i);
        expect(thirtyItems.find((li) => /Mock exams/i.test(li.textContent))).toHaveTextContent(/Coming Soon/i);
        expect(thirtyItems.find((li) => /Progress tracking/i.test(li.textContent))).toHaveTextContent(/Coming Soon/i);
        expect(thirtyItems.find((li) => /Content updates/i.test(li.textContent))).toHaveTextContent(/Coming Soon/i);

        expect(within(getFeatureList('90-Day Access')).queryByText(/Coming Soon/i)).not.toBeInTheDocument();
    });

    it('labels unbuilt feature rows and included cells as Coming Soon in the comparison matrix', () => {
        render(<Pricing />);

        const table = screen.getByRole('table');
        const rows = within(table).getAllByRole('row');
        const rowFor = (label) => rows.find((r) => {
            const cells = within(r).queryAllByRole('cell');
            return cells.length > 0 && cells[0].textContent.includes(label);
        });

        const fullReviewerRow = rowFor('Full reviewer access');
        expect(within(fullReviewerRow).getAllByRole('cell')[0]).not.toHaveTextContent(/Coming Soon/i);
        expect(within(fullReviewerRow).getAllByText('Included')).toHaveLength(3);

        const practiceRow = rowFor('Practice exams');
        expect(within(practiceRow).getAllByRole('cell')[0]).not.toHaveTextContent(/Coming Soon/i);
        expect(within(practiceRow).getAllByText('Included')).toHaveLength(3);

        const progressRow = rowFor('Progress tracking');
        expect(within(progressRow).getAllByRole('cell')[0]).toHaveTextContent(/Coming Soon/i);
        expect(within(progressRow).getAllByText('Included (Coming Soon)')).toHaveLength(3);

        const mockExamsRow = rowFor('Mock exams');
        expect(within(mockExamsRow).getAllByRole('cell')[0]).toHaveTextContent(/Coming Soon/i);
        expect(within(mockExamsRow).getAllByText('Not included')).toHaveLength(1);
        expect(within(mockExamsRow).getAllByText('Included (Coming Soon)')).toHaveLength(2);

        const contentUpdatesRow = rowFor('Content updates');
        expect(within(contentUpdatesRow).getAllByRole('cell')[0]).toHaveTextContent(/Coming Soon/i);
        expect(within(contentUpdatesRow).getAllByText('Not included')).toHaveLength(1);
        expect(within(contentUpdatesRow).getAllByText('Included (Coming Soon)')).toHaveLength(2);
    });
});

describe('DashboardPlans Coming Soon labels', () => {
    it('shows Coming Soon badges on unbuilt features and omits them on built features', () => {
        render(<DashboardPlans user={{ purchases: [] }} />);

        const sevenItems = within(getFeatureList('7-Day Access')).getAllByRole('listitem');
        expect(sevenItems.find((li) => /Full reviewer access/i.test(li.textContent))).not.toHaveTextContent(/Coming Soon/i);
        expect(sevenItems.find((li) => /Practice exams/i.test(li.textContent))).not.toHaveTextContent(/Coming Soon/i);
        expect(sevenItems.find((li) => /Progress tracking/i.test(li.textContent))).toHaveTextContent(/Coming Soon/i);

        const thirtyItems = within(getFeatureList('30-Day Access')).getAllByRole('listitem');
        expect(thirtyItems.find((li) => /Full reviewer access/i.test(li.textContent))).not.toHaveTextContent(/Coming Soon/i);
        expect(thirtyItems.find((li) => /Practice exams/i.test(li.textContent))).not.toHaveTextContent(/Coming Soon/i);
        expect(thirtyItems.find((li) => /Mock exams/i.test(li.textContent))).toHaveTextContent(/Coming Soon/i);
        expect(thirtyItems.find((li) => /Progress tracking/i.test(li.textContent))).toHaveTextContent(/Coming Soon/i);
        expect(thirtyItems.find((li) => /Content updates/i.test(li.textContent))).toHaveTextContent(/Coming Soon/i);

        expect(within(getFeatureList('90-Day Access')).queryByText(/Coming Soon/i)).not.toBeInTheDocument();
    });
});
