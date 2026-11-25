# Idea: read-only group membership (`IS_READER_OF`)

Status: idea only, not implemented. Needs planning before a ticket is written.

## Problem

Being a member of a group (`(user)-[:IS_IN_GROUP]->(group)`) currently gives the member, on the group node itself:

- `READ`: everything inside a group is shared, this is intended.
- `CREATE`: members may add nodes and relations inside the group. This is wanted in **operational groups** (teams that
  work together on the same tree).

It is **not** wanted in **read-only groups** (e.g. an audience that may look at a published tree, a mailing list or a
customer group). There, members must not be able to add anything, and, as `READ` and `CREATE` on the group node can be
passed on without an explicit relation, they must not be able to hand `CREATE` to others either.

`UPDATE`, `DELETE` and `GOVERN` are unaffected: they always need an explicit `OWNS` or `HAS_X_ACCESS` relation to the
group, and stay with the group's owner.

Note: since `HAS_GOVERN_ACCESS` exists, members can no longer pass on `READ` or `CREATE` on the group node to others, as
handing out access needs `GOVERN`, which membership does not give. What remains of the problem is only the `CREATE`
part: members of a read-only group can still add nodes and relations inside of the group.

A workaround which works today: give the readers `HAS_READ_ACCESS` (and `HAS_SEARCH_ACCESS`) to the group instead of
membership. Under "lowest link wins", `(user)-[:HAS_READ_ACCESS]->(group)-[:OWNS]->(data)` gives read-only access to the
group's tree. It behaves like a read-only flag on the group, but access is not delegated to nested groups and the search
access precalculation is more expensive, as it is calculated per user instead of per group.

## Options considered

1. **New relation type `IS_READER_OF`** (preferred). A user with `(user)-[:IS_READER_OF]->(group)` gets the access that
   group members get through `READ`, but no `CREATE`. Membership semantics stay unchanged for `IS_IN_GROUP`.
2. **Property on `IS_IN_GROUP`**, e.g. `readOnly: true`. Same effect without a new type, but every access query then has
   to evaluate one more property on every group hop, and the property can be changed by editing the relation.
3. **Property on the group node.** Applies to all members at once, but a group can then not mix readers and writers.

## Why option 1

- The relation type is visible in the graph structure and in every query without extra property checks.
- Existing queries and data are untouched; only the group-hop part of the access queries learns one more type.
- It composes with the existing rule "lowest link in a path wins, highest path overall wins".

## Open questions

- Which of the access kinds beyond `READ` does a reader get when the group `OWNS` or has `HAS_X_ACCESS` to elements?
  (Likely: only `READ`/`SEARCH`, whatever the group holds, i.e. a reader hop caps the path at `READ` and `SEARCH`.)
- Can a user be reader and member at the same time? (Best path wins, so member.)
- Who may create `IS_READER_OF`? Same guard as `IS_IN_GROUP`, or only `READ` on the group?
- Migration of the access caches and the Elasticsearch search access precompute.
- Interaction with the guard for grant relations (`AccessGrantingRelationGuardService`) and the `OWNS`/`IS_IN_GROUP`
  rules.
- Naming: `IS_READER_OF` vs. `IS_READONLY_IN_GROUP`.
