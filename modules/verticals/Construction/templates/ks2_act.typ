// Unified form KS-2 (OKUD 0322005) — Typst template for FlexCRM Construction vertical
#set page(paper: "a4", margin: (top: 15mm, bottom: 15mm, left: 15mm, right: 12mm))
#set text(font: "DejaVu Sans", size: 9pt)

#let data = json.decode(sys.inputs.at("payload", default: "{}"))

#align(right)[
  #text(size: 7.5pt)[Унифицированная форма № КС-2 · ОКУД 0322005]
]

#v(4pt)
#align(center)[
  #text(size: 12pt, weight: "bold")[АКТ О ПРИЕМКЕ ВЫПОЛНЕННЫХ РАБОТ № #data.at("act_number", default: "—")]
  #linebreak()
  #text(size: 9pt)[Дата составления: #data.at("act_date", default: "") · Отчётный период: #data.at("period_start", default: "") — #data.at("period_end", default: "")]
]

#v(8pt)
#table(
  columns: (32%, 68%),
  stroke: 0.5pt,
  [*Объект строительства*], [#data.at("site_name", default: "") (#data.at("site_code", default: ""))],
  [*Смета / редакция*], [#data.at("estimate_number", default: "")],
  [*Контрагент*], [#data.at("counterparty_name", default: "") (ИНН #data.at("counterparty_inn", default: ""))],
  [*Контрольный хеш (RFC 8785 JCS)*], [#text(size: 7.5pt)[#data.at("document_jcs_sha256", default: "pending")]],
)

#v(8pt)
#table(
  columns: (6%, 16%, 34%, 10%, 10%, 12%, 12%),
  stroke: 0.5pt,
  [*№*], [*Шифр*], [*Наименование работ*], [*Ед. ОКЕИ*], [*Кол-во*], [*Цена (без НДС)*], [*Сумма (с НДС)*],
  ..data.at("lines", default: ()).map(row => (
    str(row.at("line_no", default: "")),
    str(row.at("normative_code", default: "")),
    str(row.at("work_name", default: "")),
    str(row.at("okei_unit_code", default: "")),
    str(row.at("quantity", default: "0.000000")),
    str(row.at("unit_price_display", default: "0.00")),
    str(row.at("gross_display", default: "0.00")),
  )).flatten()
)

#v(8pt)
#align(right)[
  *Итого без НДС:* #data.at("total_net_display", default: "0.00") #data.at("currency", default: "RUB") \
  *НДС:* #data.at("total_vat_display", default: "0.00") #data.at("currency", default: "RUB") \
  *Всего к приемке (с НДС):* #data.at("total_gross_display", default: "0.00") #data.at("currency", default: "RUB")
]

#v(12pt)
#text(size: 7.5pt)[Хранение по 402-ФЗ ст. 29 до: #data.at("statutory_hold_until", default: "—")]
