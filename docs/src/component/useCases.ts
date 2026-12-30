// The use cases of the start page and the READMEs. `period`: seconds of one cycle of the shimmer, `offset`: seconds
// until the first one. The periods are different primes, and the offsets were picked so that two labels rarely shimmer
// at the same time.
export const useCases = {
  crm: { text: "CRM", icon: "users", period: 23, offset: 16 },
  "master-data": {
    text: "Master data management",
    icon: "database",
    period: 29,
    offset: 5,
  },
  "enterprise-search": {
    text: "Enterprise search",
    icon: "search",
    period: 31,
    offset: 15,
  },
  "archives-wikis": {
    text: "Archives and wikis",
    icon: "book-open",
    period: 37,
    offset: 8,
  },
  collections: {
    text: "Collections and inventories",
    icon: "boxes",
    period: 41,
    offset: 14,
  },
} as const;

export type UseCase = keyof typeof useCases;
