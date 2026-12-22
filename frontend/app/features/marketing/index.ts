export { default as MarketingScreen } from './MarketingScreen.vue'
export { default as SegmentBuilder } from './SegmentBuilder.vue'
export { default as ConsentHistory } from './ConsentHistory.vue'
export { default as CampaignWizard } from './CampaignWizard.vue'
export { default as CampaignReport } from './CampaignReport.vue'
export {
  ALLOWED_SEGMENT_FIELDS,
  MARKETING_CHANNEL_LABELS,
  MAX_RULE_CONDITIONS,
  MAX_RULE_DEPTH,
  MAX_STATIC_CONTACTS,
  SEGMENT_FIELD_LABELS,
  SEGMENT_OPERATORS,
  SEGMENT_OPERATOR_LABELS,
  buildChannelLabel,
  buildConsentActionLabel,
  buildExclusionReasonLabel,
  compareEvaluatedSegments,
  evaluateSegmentCandidates,
  isAllowedSegmentField,
  isMarketingApiConfigured,
  isMarketingApiUnavailableError,
  isSegmentRuleGroup,
  isValidPurpose,
  isValidUuid,
  parseStaticContactIds,
  validateSegmentRuleTree,
} from './marketingRequest'
export type {
  AllowedSegmentField,
  EvaluationDuplicateItem,
  EvaluationEligibleItem,
  EvaluationExcludedItem,
  EvaluationSummary,
  MarketingChannel,
  RuleValidationResult,
  SegmentCandidateInput,
  SegmentCondition,
  SegmentEvaluationResult,
  SegmentLogic,
  SegmentMode,
  SegmentOperator,
  SegmentOverlapComparison,
  SegmentRecord,
  SegmentRuleGroup,
} from './marketingRequest'
export type { ConsentInspectPayload, SegmentEvaluatePayload, SegmentSavePayload } from './SegmentBuilder.vue'
export type { ConsentEvidenceItem } from './ConsentHistory.vue'
export type { CampaignDraft } from './CampaignWizard.vue'
export type { CampaignDeliveryItem } from './CampaignReport.vue'
