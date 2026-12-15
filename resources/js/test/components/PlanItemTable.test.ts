import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import PlanItemTable from '@/Components/Kinetik/PlanItemTable.vue';

const props = { rows: [], canSendToAtasan: false, emptyText: 'Kosong', selected: [] };
const headers = (showSent?: boolean) => mount(PlanItemTable, { props: showSent === undefined ? props : { ...props, showSent } }).findAll('th').map((t) => t.text());

describe('PlanItemTable', () => {
    it('drops the Dikirim column while Kirim ke atasan is off, and keeps it by default', () => {
        expect(headers(false)).not.toContain('Dikirim');
        expect(headers()).toContain('Dikirim');
    });
});
