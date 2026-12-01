#set page(paper: "a4", margin: 16mm)
#set text(font: "Noto Sans", lang: "ru", size: 9pt)
#let data = json("snapshot.json")

= Акт оказанных услуг
№ #text(data.number) от #text(data.date)

Исполнитель: #text(data.seller.name), ИНН #text(data.seller.inn) Заказчик: #text(data.buyer.name), ИНН #text(data.buyer.inn)

#table(
  columns: (auto, 1fr, auto, auto, auto, auto, auto, auto),
  table.header([№], [Услуга], [Кол-во], [Цена], [Сумма], [Ставка], [НДС], [Всего]),
  ..data.rows.map(value => text(value)),
)

*Итого:* #text(data.total) руб. Исполнитель: #h(40mm) Заказчик:
