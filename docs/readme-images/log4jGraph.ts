// The elements of the log4j example, as in the scenario general.log4jExample of the reference dataset.
// Highlight: 1 = red (software), 2 = blue (customers).
const node = (id: string, type: string, name: string, hl: number) => ({ id, type, data: { name, hl } });
const relation = (type: string, start: string, end: string, hl: number) => ({
  id: start + type + end,
  type,
  start,
  end,
  data: { hl },
});

const ids = { Acme: 'ac', Nordlys: 'no', Birk: 'bi' };
type Customer = keyof typeof ids;

export function customerGraph(customers: Customer[]) {
  const usesShop = customers.some((customer) => customer !== 'Birk');
  const usesInvoices = customers.includes('Birk');
  return [
    ...customers.map((customer) => node(ids[customer], 'Customer', customer, 2)),
    ...(usesShop ? [node('sh', 'Product', 'Shop 4.1', 1), node('ps', 'Library', 'payment-sdk', 1)] : []),
    ...(usesInvoices ? [node('iv', 'Product', 'Invoices 2.3', 1)] : []),
    node('lj', 'Library', 'log4j-core 2.14', 1),
    ...customers.map((customer) => relation('RUNS', ids[customer], customer === 'Birk' ? 'iv' : 'sh', 2)),
    ...(usesShop ? [relation('DEPENDS_ON', 'sh', 'ps', 1), relation('DEPENDS_ON', 'ps', 'lj', 1)] : []),
    ...(usesInvoices ? [relation('DEPENDS_ON', 'iv', 'lj', 1)] : []),
  ];
}
