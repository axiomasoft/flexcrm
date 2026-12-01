#let data = json("snapshot.json")
#set page(paper: "a4", margin: 18mm)
#set text(font: "DejaVu Sans", lang: "ru", size: 9pt)
#align(right)[Форма по ОКУД 0322006]
#align(center)[
  *КС-3. Справка о стоимости выполненных работ и затрат № #data.header.act_number* \
  Отчетный период с #data.header.period_from по #data.header.period_to
]
#table(
  columns: (1fr, auto, auto, auto),
  inset: 5pt,
  table.header([Показатель], [С начала работ], [С начала года], [За период]),
  [Стоимость без НДС, коп.], data.header.cum_since_start_excl_vat_minor,
  data.header.cum_since_year_excl_vat_minor, data.header.period_excl_vat_minor,
)
#align(right)[
  НДС за период, коп. #data.header.period_vat_minor \
  Всего с НДС, коп. #data.header.period_incl_vat_minor \
  *К оплате, коп. #data.header.net_payable_minor*
]
Подрядчик #line(length: 27mm, stroke: 0.4pt) #h(1fr) Заказчик #line(length: 27mm, stroke: 0.4pt)
