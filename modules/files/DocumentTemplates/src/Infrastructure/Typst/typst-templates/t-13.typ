#set page(paper: "a4", margin: 16mm)
#set text(font: "Noto Sans", lang: "ru", size: 9pt)
#let data = json("snapshot.json")
= Т-13 · Табель учёта рабочего времени
№ #text(str(data.at("number", default: ""))) • #text(str(data.at("date", default: "")))

Организация: #text(str(data.at("organization", default: ""))) \
Контрагент: #text(str(data.at("counterparty", default: ""))) \
Период: #text(str(data.at("period", default: "")))

#table(
  columns: 6,
  table.header(repeat: true, [*№*], [*Фамилия, имя, отчество*], [*Табельный номер*], [*Период*], [*Дни*], [*Часы*]),
  ..data.at("rows", default: ()).map(value => text(str(value))),
)

Итого: #text(str(data.at("total", default: "")))

Ответственный: #text(str(data.at("responsible", default: "")))
