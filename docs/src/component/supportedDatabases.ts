// Data of `<SupportedDatabases />`, shared by the HTML component and its markdown port. The logos are in
// `public/databases/<id>.png`.

export interface Database {
  id: string;
  name: string;
  url: string;
  license: string;
  /** Not supported yet: shown grayed out. */
  planned?: boolean;
}

export type CategoryId =
  | "graph"
  | "documents"
  | "search"
  | "object-storage"
  | "key-value-store"
  | "message-broker";

export interface DatabaseCategory {
  id: CategoryId;
  purpose: string;
  primary: Database;
  alternatives: Database[];
}

export const databaseCategories: DatabaseCategory[] = [
  {
    id: "graph",
    purpose: "Graph",
    primary: {
      id: "neo4j",
      name: "Neo4j",
      url: "https://neo4j.com",
      license: "GPL-3.0",
    },
    alternatives: [
      {
        id: "memgraph",
        name: "Memgraph",
        url: "https://memgraph.com",
        license: "BSL-1.1",
        planned: true,
      },
    ],
  },
  {
    id: "documents",
    purpose: "Documents",
    primary: {
      id: "mongodb",
      name: "MongoDB",
      url: "https://www.mongodb.com",
      license: "SSPL-1.0",
    },
    alternatives: [],
  },
  {
    id: "search",
    purpose: "Search",
    primary: {
      id: "elasticsearch",
      name: "Elasticsearch",
      url: "https://www.elastic.co/elasticsearch",
      license: "AGPL / SSPL / ELv2",
    },
    alternatives: [
      {
        id: "opensearch",
        name: "OpenSearch",
        url: "https://opensearch.org",
        license: "Apache-2.0",
        planned: true,
      },
      {
        id: "quickwit",
        name: "Quickwit",
        url: "https://quickwit.io",
        license: "Apache-2.0",
        planned: true,
      },
    ],
  },
  {
    id: "object-storage",
    purpose: "Object storage",
    primary: {
      id: "versitygw",
      name: "Versity Gateway",
      url: "https://github.com/versity/versitygw",
      license: "Apache-2.0",
    },
    alternatives: [
      {
        id: "seaweedfs",
        name: "SeaweedFS",
        url: "https://github.com/seaweedfs/seaweedfs",
        license: "Apache-2.0",
      },
      {
        id: "minio",
        name: "MinIO",
        url: "https://github.com/minio/minio",
        license: "AGPL-3.0",
      },
    ],
  },
  {
    id: "key-value-store",
    purpose: "Key-value store",
    primary: {
      id: "redis",
      name: "Redis",
      url: "https://redis.io",
      license: "AGPL / SSPL / RSALv2",
    },
    alternatives: [
      {
        id: "valkey",
        name: "Valkey",
        url: "https://valkey.io",
        license: "BSD-3-Clause",
      },
      {
        id: "dragonfly",
        name: "Dragonfly",
        url: "https://www.dragonflydb.io",
        license: "DSAL",
      },
    ],
  },
  {
    id: "message-broker",
    purpose: "Message broker",
    primary: {
      id: "rabbitmq",
      name: "RabbitMQ",
      url: "https://www.rabbitmq.com",
      license: "MPL-2.0",
    },
    alternatives: [],
  },
];

/** All categories, or only the given one, for the page of a single category. */
export function selectCategories(category?: CategoryId): DatabaseCategory[] {
  const selected = databaseCategories.filter(
    (entry) => category === undefined || entry.id === category,
  );
  if (selected.length === 0) {
    throw new Error(`Unknown database category "${category}"`);
  }
  return selected;
}
