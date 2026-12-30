// The HTML render target's implicit component registry.
//
// MDX content no longer imports components directly (see Phase 1 of the
// markdown-output changeset) — every page shell passes this map to
// `<Content components={htmlComponents} />` instead. `@astrojs/mdx` spreads
// it last into `_components`, so any capitalized tag in an .mdx file
// (`<Code>`, `<Link>`, ...) resolves through here.
//
// Keep this in sync with `src/mdmx/registry/index.ts`, the markdown-target
// counterpart — both are driven by the same set of tags used across the
// `.mdx` content files.
import { Code } from "astro-expressive-code/components";

import Check from "./Check.astro";
import CommandGroupList from "./CommandGroupList.astro";
import ComparisonCard from "./ComparisonCard.astro";
import ElementIdTool from "./ElementIdTool.astro";
import EndpointGroupList from "./EndpointGroupList.astro";
import ExprExample from "./ExprExample.astro";
import ExprOperatorList from "./ExprOperatorList.astro";
import ExprPlayground from "./ExprPlayground.astro";
import ExprSignature from "./ExprSignature.astro";
import GrantMatrix from "./GrantMatrix.astro";
import Iframe from "./Iframe.astro";
import Info from "./Info.astro";
import Link from "./Link.astro";
import Missing from "./Missing.astro";
import Note from "./Note.astro";
import Persona from "./Persona.astro";
import SchemaList from "./SchemaList.astro";
import SearchResponseCard from "./SearchResponseCard.astro";
import SearchStep from "./SearchStep.astro";
import SupportedDatabases from "./SupportedDatabases.astro";
import TwoColumn from "./TwoColumn.astro";
import UseCaseLabel from "./UseCaseLabel.astro";

export const htmlComponents = {
  Check,
  Code,
  CommandGroupList,
  ComparisonCard,
  ElementIdTool,
  ExprExample,
  ExprOperatorList,
  ExprPlayground,
  ExprSignature,
  EndpointGroupList,
  GrantMatrix,
  Iframe,
  Info,
  Link,
  Missing,
  Note,
  Persona,
  SchemaList,
  SearchResponseCard,
  SearchStep,
  SupportedDatabases,
  TwoColumn,
  UseCaseLabel,
};
