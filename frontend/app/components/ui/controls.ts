import { NSelect, selectProps, type SelectInst, type SelectSlots } from 'naive-ui'
import { computed, defineComponent, h, ref, watch, type SlotsType } from 'vue'

export function isAppearanceTarget(target: EventTarget | null) {
  return target instanceof Element && !!target.closest('[data-fx-appearance]')
}

export const FxSelect = defineComponent({
  name: 'FxSelect',
  props: selectProps,
  slots: Object as SlotsType<SelectSlots>,
  setup(props, { slots, expose }) {
    const select = ref<SelectInst>()
    expose({
      focus: () => select.value?.focus(),
      blur: () => select.value?.blur(),
      focusInput: () => select.value?.focusInput(),
      blurInput: () => select.value?.blurInput(),
    } satisfies SelectInst)

    const localShow = ref(false)
    const open = computed(() => props.show ?? localShow.value)
    let changingAppearance = false
    // Naive requests close on both blur and clickoutside. Track the gesture
    // only while this menu is open, without cancelling focus or DOM events.
    watch(open, (visible, _, onCleanup) => {
      if (!visible || typeof window === 'undefined') return
      const controller = new AbortController()
      const options = { capture: true, signal: controller.signal }
      const start = (event: Event) => { changingAppearance = isAppearanceTarget(event.target) }
      const end = () => { changingAppearance = false }
      document.addEventListener('mousedown', start, options)
      document.addEventListener('touchstart', start, options)
      document.addEventListener('keydown', end, options)
      // Keep the guard through the capture phase used by clickoutside.
      for (const event of ['mouseup', 'touchend', 'touchcancel']) {
        document.addEventListener(event, end, { signal: controller.signal })
      }
      onCleanup(() => {
        controller.abort()
        end()
      })
    }, { immediate: true })

    function updateShow(show: boolean) {
      if (!show && changingAppearance) return
      localShow.value = show
      for (const listener of [props.onUpdateShow, props['onUpdate:show']]) {
        if (Array.isArray(listener)) listener.forEach(fn => fn(show))
        else listener?.(show)
      }
    }

    return () => h(NSelect, {
      ...props,
      ref: select,
      show: open.value,
      onUpdateShow: updateShow,
      'onUpdate:show': undefined,
    }, slots)
  },
})

// Explicit proxies with Naive's native props and slots. Fx compositions live in their own SFCs.
export {
  NBadge as FxBadge,
  NBreadcrumb as FxBreadcrumb,
  NBreadcrumbItem as FxBreadcrumbItem,
  NButtonGroup as FxButtonGroup,
  NCard as FxCard,
  NCheckbox as FxCheckbox,
  NCollapseTransition as FxCollapseTransition,
  NConfigProvider as FxConfigProvider,
  NDatePicker as FxDatePicker,
  NDialogProvider as FxDialogProvider,
  NDivider as FxDivider,
  NDrawer as FxDrawer,
  NDrawerContent as FxDrawerContent,
  NDropdown as FxDropdown,
  NEmpty as FxEmpty,
  NFlex as FxFlex,
  NForm as FxForm,
  NFormItem as FxFormItem,
  NGi as FxGi,
  NGrid as FxGrid,
  NIcon as FxIconBox,
  NInput as FxInput,
  NInput as FxTextField,
  NInputNumber as FxInputNumber,
  NMessageProvider as FxMessageProvider,
  NModal as FxModal,
  NPopover as FxPopover,
  NRadioButton as FxRadioButton,
  NRadioGroup as FxRadioGroup,
  NResult as FxResult,
  NSpin as FxSpin,
  NSwitch as FxSwitch,
  NTab as FxTab,
  NTable as FxTable,
  NTabs as FxTabs,
  NTag as FxTag,
  NText as FxText,
  NTooltip as FxTooltip,
  NUpload as FxUpload,
  dateRuRU,
  ruRU,
  type DropdownOption,
  type InputInst,
  type UploadFileInfo,
  type UploadInst,
  useMessage,
} from 'naive-ui'
