import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  AUTOMATION_PROTOTYPE_BANNER,
  AutomationPrototype,
  DEMO_SAMPLES,
  cloneRule,
  createInitialAutomationRules,
  createInitialProcessInstances,
  evaluateRulesOnSample,
  getRuleCurrentStep,
} from '~/features/automation-prototype'

describe('UI-68 automation-prototype pure evaluation helpers', () => {
  it('detects conflict between two set_owner rules and unavailable 1C integration on deal sample', () => {
    const rules = createInitialAutomationRules()
    const sample = DEMO_SAMPLES.find((s) => s.id === 'sample-deal-conflict')!
    const result = evaluateRulesOnSample(rules, sample)

    expect(result.conflicts).toHaveLength(1)
    expect(result.conflicts[0]!.targetField).toBe('assigned_team')
    expect(result.conflicts[0]!.ruleIds).toContain('rule-hot-deal-task')
    expect(result.conflicts[0]!.ruleIds).toContain('rule-conflict-auto-assign')

    expect(result.unavailableIntegrations.map((r) => r.id)).toContain('rule-erp-sync')
    expect(result.matchedRules.map((e) => e.rule.id)).toContain('rule-approval-notify')
    expect(result.hasBlockers).toBe(true)
  })

  it('flags missing assignee rule on incoming web form request sample', () => {
    const rules = createInitialAutomationRules()
    const sample = DEMO_SAMPLES.find((s) => s.id === 'sample-request-no-owner')!
    const result = evaluateRulesOnSample(rules, sample)

    expect(result.missingAssigneeRules.map((r) => r.id)).toEqual(['rule-missing-assignee'])
    expect(result.hasBlockers).toBe(true)
  })

  it('clears conflict when one competing rule is paused or aligned', () => {
    const rules = createInitialAutomationRules().map(cloneRule)
    const conflictRule = rules.find((r) => r.id === 'rule-conflict-auto-assign')!
    const erpRule = rules.find((r) => r.id === 'rule-erp-sync')!
    conflictRule.status = 'paused'
    erpRule.status = 'paused'

    const sample = DEMO_SAMPLES.find((s) => s.id === 'sample-deal-conflict')!
    const result = evaluateRulesOnSample(rules, sample)

    expect(result.conflicts).toHaveLength(0)
    expect(result.unavailableIntegrations).toHaveLength(0)
    expect(result.missingAssigneeRules).toHaveLength(0)
    expect(result.hasBlockers).toBe(false)
    expect(result.matchedRules.length).toBeGreaterThanOrEqual(2)
  })

  it('identifies current approval step and missing assignee process instance', () => {
    const instances = createInitialProcessInstances()
    const approval = instances.find((i) => i.id === 'inst-deal-412')!
    const missing = instances.find((i) => i.id === 'inst-proc-88')!

    expect(getRuleCurrentStep(approval)?.title).toBe('Юридическая экспертиза')
    expect(getRuleCurrentStep(approval)?.assignee).toBe('Игорь Волков')

    expect(getRuleCurrentStep(missing)?.status).toBe('blocked_missing_assignee')
    expect(getRuleCurrentStep(missing)?.assignee).toBeNull()
  })
})

describe('UI-68 AutomationPrototype component', () => {
  let fetchSpy: ReturnType<typeof vi.fn>

  beforeEach(() => {
    fetchSpy = vi.fn(() => {
      throw new Error('fetch must not be called in UI-68 prototype')
    })
    vi.stubGlobal('fetch', fetchSpy)
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('renders explicit mock banner, distinguishes 3 concepts, and makes 0 fetch calls across all flows', async () => {
    const wrapper = mount(AutomationPrototype, {
      props: { initialTab: 'processes' },
    })

    // Honesty banner and 0-API badge
    expect(wrapper.find('[data-testid="automation-banner-label"]').text()).toBe(
      AUTOMATION_PROTOTYPE_BANNER,
    )
    expect(wrapper.find('[data-testid="automation-network-badge"]').text()).toContain(
      '0 API-запросов',
    )

    // Concept legend distinguishes template / instance / automation rule
    const legend = wrapper.find('[data-testid="concept-legend"]').text()
    expect(legend).toContain('Описание последовательности')
    expect(legend).toContain('Экземпляр процесса')
    expect(legend).toContain('Правило автоматизации')

    // Process approval route: preview -> cancel -> retry -> confirm (local)
    await wrapper.find('[data-testid="process-preview-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="process-proposal-card"]').exists()).toBe(true)
    await wrapper.find('[data-testid="process-cancel-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="process-proposal-card"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="sim-log-cancelled"]').exists()).toBe(true)

    await wrapper.find('[data-testid="process-retry-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="process-proposal-card"]').text()).toContain('попытка #2')
    await wrapper.find('[data-testid="process-confirm-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="process-log-list"]').text()).toContain('без реальных эффектов')
    expect(wrapper.find('[data-testid="sim-log-confirmed"]').exists()).toBe(true)

    // Missing assignee blocks confirmation until demo executor is assigned
    await wrapper.find('[data-testid="process-instance-inst-proc-88"]').trigger('click')
    expect(wrapper.find('[data-testid="process-missing-assignee-alert"]').exists()).toBe(true)
    await wrapper.find('[data-testid="process-preview-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="process-confirm-btn"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('[data-testid="process-proposal-blocked-reason"]').exists()).toBe(true)

    await wrapper.find('[data-testid="assign-demo-executor-p2"]').trigger('click')
    expect(wrapper.find('[data-testid="process-confirm-btn"]').attributes('disabled')).toBeUndefined()

    // Switch to automation tab
    await wrapper.find('[data-testid="tab-automation"]').trigger('click')
    expect(wrapper.find('[data-testid="panel-automation"]').exists()).toBe(true)

    // Table shows status and owner and marks unavailable integration
    const tableText = wrapper.find('[data-testid="rules-table"]').text()
    expect(tableText).toContain('Анна Смирнова')
    expect(tableText).toContain('Активно')
    expect(tableText).toContain('Интеграция недоступна')
    expect(wrapper.find('[data-testid="unavailable-badge-rule-erp-sync"]').exists()).toBe(true)

    // Default sample shows conflict and blocks confirmation
    expect(wrapper.find('[data-testid="dry-run-conflict-alert"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="dry-run-unavailable-alert"]').exists()).toBe(true)
    await wrapper.find('[data-testid="automation-preview-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="automation-confirm-btn"]').attributes('disabled')).toBeDefined()
    await wrapper.find('[data-testid="automation-cancel-btn"]').trigger('click')

    // Resolve conflict and pause unavailable integration locally in editor
    await wrapper.find('[data-testid="select-rule-rule-conflict-auto-assign"]').trigger('click')
    await wrapper.find('[data-testid="editor-status"]').setValue('paused')
    await wrapper.find('[data-testid="rule-editor"] form').trigger('submit')
    expect(wrapper.find('[data-testid="editor-feedback"]').text()).toContain('локально')

    await wrapper.find('[data-testid="select-rule-rule-erp-sync"]').trigger('click')
    await wrapper.find('[data-testid="editor-status"]').setValue('paused')
    await wrapper.find('[data-testid="rule-editor"] form').trigger('submit')

    // Retry preview: now 0 conflicts, confirmation enabled locally
    expect(wrapper.find('[data-testid="dry-run-conflict-alert"]').exists()).toBe(false)
    await wrapper.find('[data-testid="automation-retry-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="automation-proposal-card"]').text()).toContain('попытка #2')
    expect(wrapper.find('[data-testid="automation-confirm-btn"]').attributes('disabled')).toBeUndefined()
    await wrapper.find('[data-testid="automation-confirm-btn"]').trigger('click')

    // Check missing assignee sample on automation tab
    await wrapper.find('[data-testid="sample-event-select"]').setValue('sample-request-no-owner')
    expect(wrapper.find('[data-testid="dry-run-missing-assignee-alert"]').exists()).toBe(true)

    // Add local draft rule and reset demo
    await wrapper.find('[data-testid="add-local-rule-btn"]').trigger('click')
    await wrapper.find('[data-testid="automation-reset-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="simulation-log-list"]').exists()).toBe(false)

    // Strict guarantee: ZERO fetch calls
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('supports initialTab="automation" for /work/automation route', () => {
    const wrapper = mount(AutomationPrototype, {
      props: { initialTab: 'automation' },
    })
    expect(wrapper.find('[data-testid="panel-automation"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="panel-processes"]').exists()).toBe(false)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })
})
