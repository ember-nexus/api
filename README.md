# Ember Nexus: Knowledge Graph API

![GitHub License](https://img.shields.io/badge/license-Source%20First%20License%201.1-blue)
[![Docker Pulls](https://img.shields.io/docker/pulls/embernexus/api?logo=docker&label=Docker%20pulls&color=%232496ed)](https://hub.docker.com/r/embernexus/api)
[![Docker Image Version](https://img.shields.io/docker/v/embernexus/api?sort=semver&color=brightgreen)](https://hub.docker.com/r/embernexus/api)
[![Demo API](https://img.shields.io/website?url=https%3A%2F%2Freference-dataset.ember-nexus.dev%2F&label=Demo%20API)](https://reference-dataset.ember-nexus.dev/)
![GitHub Actions Workflow Status](https://img.shields.io/github/actions/workflow/status/ember-nexus/api/ci-test.yml?label=CI)
[![Docs](https://img.shields.io/badge/docs-online-blue)](https://api.docs.ember-nexus.dev/)
[![llms.txt](https://img.shields.io/badge/llms.txt-available-blue)](https://api.docs.ember-nexus.dev/llms.txt)
[![Docs: Markdown](https://img.shields.io/badge/docs-Markdown-black?logo=markdown)](https://api.docs.ember-nexus.dev/index.md)

**Stop writing the code between your databases.** Ember Nexus is a self-hosted backend that stores your connected data
and keeps graph, search and file storage behind one API. Its **hybrid search** combines full text, vectors and graph
paths in one request, and it is **secure by default**: your users and their AI agents can write their own queries, and
only find [what they may see](https://api.docs.ember-nexus.dev/reference/access-model).

**Example:** log4j has a security hole. Which customers are exposed, and who may see that?

![By hand, a security desk syncs library names into a search index, recurses through dependencies, filters customers by sales rep and merges the results. With Ember Nexus, apps, users and AI agents all use the same hybrid search.](docs/public/readme/overview.png)

| What makes it hard                      | By hand                           | With Ember Nexus                   |
| --------------------------------------- | --------------------------------- | ---------------------------------- |
| Nobody knows how deep the library sits  | A recursive query                 | `[:DEPENDS_ON*..]`                 |
| Everyone may see different customers    | A filter in every query           | Built in, for every step of a path |
| Library names need text search          | A second database to keep in sync | Hybrid search, in the same request |

## See it work

Search finds the library. The graph leads through every product that uses it, directly or not, to the customers who run
them.

![The security team sees Acme and Nordlys, who run Shop 4.1, and Birk, who runs Invoices 2.3. Shop uses payment-sdk, which uses log4j-core 2.14. Invoices uses log4j-core directly. The account manager for Acme asks through an AI agent and only finds the path from Acme.](docs/public/readme/log4j-example.png)

Try it on the public demo, without install or sign-up. This is the request of the security team
([`jq`](https://jqlang.org) shortens the response to the names of the customers):

```bash
curl -s https://reference-dataset.ember-nexus.dev/search \
  -H 'Authorization: Bearer secret-token:UQE6rrigm8Sgmx3ApwPVp9' \
  -H 'Content-Type: application/json' \
  -d '{
    "steps": [
      {
        "type": "elasticsearch-query-dsl-mixin",
        "query": { "match": { "name": { "query": "log4j-core 2.14", "operator": "and" } } }
      },
      {
        "type": "cypher-path-subset",
        "query": "UNWIND $stepResults[0].elements AS hit MATCH path=((:Customer)-[:RUNS]->(:Product)-[:DEPENDS_ON*..]->(l:Library)) WHERE l.id = hit.id RETURN path"
      },
      { "type": "element-hydration" }
    ]
  }' | jq -c '[.results[] | select(.type == "Customer").data.name] | sort'
```

```json
["Acme","Birk","Nordlys"]
```

Now send the same request with the token of Acme's account manager, `secret-token:Qfc7YxAi54cFXXrnkCMzo1`:

```json
["Acme"]
```

Hybrid search also finds text by its meaning. This query combines words and [vectors], here for support tickets:

```json
{
  "bool": {
    "should": [
      { "match": { "description": "login" } },
      { "knn": { "field": "descriptionEmbedding", "query_vector": "{{ stepResults[0].vector }}" } }
    ]
  }
}
```

The step before it turns a question like "customers are locked out" into the vector. This needs an embedding provider, and
a token with the capability `embedding.create`.

[vectors]: https://api.docs.ember-nexus.dev/reference/search/elasticsearch-query-dsl-mixin/vector-search

## Let users and AI agents write the queries

Most backends offer a few fixed searches, because an open query could leak data. Here, people and agents send the query
they need, when they need it:

- **Read-only:** a search can't change your data.
- **Checked:** queries are validated before they run. Graph queries can only look for paths.
- **Filtered:** results only hold what the token's user may see. An agent finds what its user would find, and nothing
  more.
- **Limited:** graph queries stop after 30 seconds, and a request returns at most 1,000 full elements. There is no rate
  limit yet, so set one in your reverse proxy if your instance is public.

What others can still learn, such as which types exist, is listed in the
[access model](https://api.docs.ember-nexus.dev/reference/access-model#metadata-and-timing-attacks).

Agents can learn the query language from the [documentation](https://api.docs.ember-nexus.dev/): every page is also
available as Markdown.

## What it's good for

**For connected data that different people may see different parts of:**

<table>
  <tr>
    <td width="280"><picture><source media="(prefers-reduced-motion: reduce)" srcset="docs/public/readme/crm-still.webp"><img src="docs/public/readme/crm.webp" alt="CRM" width="70"></picture></td>
    <td>Customers, contacts and deals, where each team sees its own accounts</td>
  </tr>
  <tr>
    <td width="280"><picture><source media="(prefers-reduced-motion: reduce)" srcset="docs/public/readme/master-data-still.webp"><img src="docs/public/readme/master-data.webp" alt="Master data management" width="247"></picture></td>
    <td>Customers, products and suppliers, linked to each other and to their entries in every source system. Finding duplicates is up to your own workers</td>
  </tr>
  <tr>
    <td width="280"><picture><source media="(prefers-reduced-motion: reduce)" srcset="docs/public/readme/enterprise-search-still.webp"><img src="docs/public/readme/enterprise-search.webp" alt="Enterprise search" width="174"></picture></td>
    <td>Records and files from many systems, in one search. You bring the connectors</td>
  </tr>
  <tr>
    <td width="280"><picture><source media="(prefers-reduced-motion: reduce)" srcset="docs/public/readme/archives-wikis-still.webp"><img src="docs/public/readme/archives-wikis.webp" alt="Archives and wikis" width="182"></picture></td>
    <td>Documents linked to topics, people and earlier versions</td>
  </tr>
  <tr>
    <td width="280"><picture><source media="(prefers-reduced-motion: reduce)" srcset="docs/public/readme/collections-still.webp"><img src="docs/public/readme/collections.webp" alt="Collections and inventories" width="255"></picture></td>
    <td>Items, parts, places and owners, down to the last dependency</td>
  </tr>
</table>

## Also built in

- **[Files](https://api.docs.ember-nexus.dev/guide/working-with-files):** attach a file to any element, up to 10 GiB by
  default, with resumable uploads. It follows the same access rules as the element.
- **[WebDAV](https://api.docs.ember-nexus.dev/reference/webdav):** open your data as folders in a file manager, tested
  with GNOME, KDE and rclone. Uploads are limited to 100 MB per file.
- **[Embeddings](https://api.docs.ember-nexus.dev/reference/schemas/types/vector):** search by meaning, not only by
  words. Vectors are calculated from your text by any OpenAI-compatible provider, hosted or local.
- **[Workers](https://api.docs.ember-nexus.dev/guide/workers):** let your own programs react to changes, for example to
  create previews or extract text from PDFs.
- **Scaling:** run several API containers side by side, and scale each database on its own.

## Run your own

Runs on Neo4j, Elasticsearch, MongoDB, Redis, RabbitMQ and S3-compatible storage. You need Docker and about 8 GB of RAM.
The [installation guide](https://api.docs.ember-nexus.dev/getting-started/installation) has a complete Docker Compose
file for AMD and ARM.

## License

Ember Nexus is [source first](https://sourcefirst.com/): the code is public, and the
[Source First License 1.1](LICENSE) lets you use, change and share it for free for **non-commercial purposes**, such as
personal projects, research and study. For **commercial use**, please contact us:
[info@ember-nexus.dev](mailto:info@ember-nexus.dev).

## When to pick something else

- **Small apps:** one table and a login form don't need six databases. Docker Compose starts them for you, but you still
  run them.
- **Analytics and time series:** checking access on every record makes large analytical queries slow, and there is no
  special support for time series.

Ember Nexus has no graphical interface yet, but one is in development.

[Documentation](https://api.docs.ember-nexus.dev/) · [Docker Hub](https://hub.docker.com/r/embernexus/api) ·
[Demo dataset](https://github.com/ember-nexus/reference-dataset) · [Discord](https://discord.gg/qbQFBrJrRC)
