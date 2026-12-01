#set page(paper: "a4", margin: 16mm)
#set text(font: "Noto Sans", lang: "ru", size: 9pt)
#let data = json("snapshot.json")

= Счёт на оплату
№ #text(data.number) от #text(data.date)

Поставщик: #text(data.seller.name), ИНН #text(data.seller.inn), КПП #text(data.seller.kpp) Покупатель: #text(data.buyer.name), ИНН #text(data.buyer.inn), КПП #text(data.buyer.kpp)

#table(
  columns: (auto, 1fr, auto, auto, auto, auto, auto, auto),
  table.header([№], [Наименование], [Кол-во], [Цена], [Сумма], [Ставка], [НДС], [Всего]),
  ..data.rows.map(value => text(value)),
)

*К оплате:* #text(data.total) руб. · *НДС:* #text(data.tax) руб.
