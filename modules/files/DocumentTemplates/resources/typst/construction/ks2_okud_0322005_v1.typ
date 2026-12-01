#let data = json("snapshot.json")
#set page(paper: "a4", margin: 18mm)
#set text(font: "DejaVu Sans", lang: "ru", size: 9pt)
#align(right)[Форма по ОКУД 0322005]
#align(center)[
  *КС-2. Акт о приемке выполненных работ № #data.header.act_number* \
  Отчетный период с #data.header.period_from по #data.header.period_to
]
#table(
  columns: (auto, 1fr, auto, auto, auto),
  inset: 5pt,
  table.header([№], [Позиция сметы], [Количество], [Цена, коп.], [Сумма, коп.]),
  ..data.lines.map(line => (
    str(line.line_no), line.estimate_item_id, str(line.accepted_qty),
    str(line.unit_price_minor), str(line.line_total_minor),
  )).flatten(),
)
#align(right)[
  Всего без НДС, коп. #data.header.period_excl_vat_minor \
  НДС, коп. #data.header.period_vat_minor \
  *Всего с НДС, коп. #data.header.period_incl_vat_minor*
]
Сдал #line(length: 27mm, stroke: 0.4pt) #h(1fr) Принял #line(length: 27mm, stroke: 0.4pt)
