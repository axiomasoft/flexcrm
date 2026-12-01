#set page(paper: "a4", margin: 16mm)
#set text(font: "Noto Sans", lang: "ru", size: 9pt)
#let data = json("snapshot.json")
= КС-3 · Справка о стоимости выполненных работ и затрат
№ #text(str(data.at("number", default: ""))) • #text(str(data.at("date", default: "")))

Организация: #text(str(data.at("organization", default: ""))) \
Контрагент: #text(str(data.at("counterparty", default: ""))) \
Период: #text(str(data.at("period", default: "")))

#table(
  columns: 5,
  table.header(repeat: true, [*№*], [*Объект / вид работ*], [*С начала работ*], [*С начала года*], [*За период*]),
  ..data.at("rows", default: ()).map(value => text(str(value))),
)

Итого: #text(str(data.at("total", default: "")))

Ответственный: #text(str(data.at("responsible", default: "")))
