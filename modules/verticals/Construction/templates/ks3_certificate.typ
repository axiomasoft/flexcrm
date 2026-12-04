// Unified form KS-3 (OKUD 0322006) — Typst template for FlexCRM Construction vertical
#set page(paper: "a4", margin: (top: 15mm, bottom: 15mm, left: 15mm, right: 12mm))
#set text(font: "DejaVu Sans", size: 9pt)

#let data = json.decode(sys.inputs.at("payload", default: "{}"))

#align(right)[
  #text(size: 7.5pt)[Унифицированная форма № КС-3 · ОКУД 0322006]
]

#v(4pt)
#align(center)[
  #text(size: 12pt, weight: "bold")[СПРАВКА О СТОИМОСТИ ВЫПОЛНЕННЫХ РАБОТ И ЗАТРАТ № #data.at("certificate_number", default: "—")]
  #linebreak()
  #text(size: 9pt)[Дата: #data.at("certificate_date", default: "") · Отчётный период: #data.at("period_start", default: "") — #data.at("period_end", default: "")]
]

#v(8pt)
#table(
  columns: (35%, 65%),
  stroke: 0.5pt,
  [*Объект строительства*], [#data.at("site_name", default: "") (#data.at("site_code", default: ""))],
  [*Направление расчёта*], [#data.at("accounting_direction", default: "")],
  [*Включённые акты КС-2*], [#data.at("included_ks2_numbers", default: "")],
)

#v(8pt)
#table(
  columns: (46%, 18%, 18%, 18%),
  stroke: 0.5pt,
  [*Показатель стоимости*], [*С начала проведения работ*], [*С начала года*], [*За отчётный период*],
  [Стоимость выполненных работ (без НДС)],
  [#data.at("cumulative_since_start_display", default: "0.00")],
  [#data.at("cumulative_ytd_display", default: "0.00")],
  [#data.at("period_net_display", default: "0.00")],
  [НДС (метод Гамильтона)], [—], [—], [#data.at("period_vat_display", default: "0.00")],
  [*Всего с учётом НДС*], [—], [—], [*#data.at("period_gross_display", default: "0.00")*],
)

#v(12pt)
#text(size: 7.5pt)[Валюта расчёта: #data.at("currency", default: "RUB") · Хранение по 402-ФЗ до: #data.at("statutory_hold_until", default: "—")]
