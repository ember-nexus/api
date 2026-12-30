// The markdown render target's implicit component registry — the
// `mdmx`-side counterpart of `src/component/registry.html.ts`. Every
// exported function takes the same props its `.astro` twin does and returns
// mdast node(s) instead of rendering HTML.
import { Check } from "./Check.ts";
import { Code } from "./Code.ts";
import { CommandGroupList } from "./CommandGroupList.ts";
import { ComparisonCard } from "./ComparisonCard.ts";
import { ElementIdTool } from "./ElementIdTool.ts";
import { EndpointGroupList } from "./EndpointGroupList.ts";
import { ExprExample } from "./ExprExample.ts";
import { ExprOperatorList } from "./ExprOperatorList.ts";
import { ExprPlayground } from "./ExprPlayground.ts";
import { ExprSignature } from "./ExprSignature.ts";
import { GrantMatrix } from "./GrantMatrix.ts";
import { Iframe } from "./Iframe.ts";
import { Info } from "./Info.ts";
import { Link } from "./Link.ts";
import { Missing } from "./Missing.ts";
import { Note } from "./Note.ts";
import { Persona } from "./Persona.ts";
import { SchemaList } from "./SchemaList.ts";
import { SearchResponseCard } from "./SearchResponseCard.ts";
import { SearchStep } from "./SearchStep.ts";
import { SupportedDatabases } from "./SupportedDatabases.ts";
import { TwoColumn } from "./TwoColumn.ts";
import { UseCaseLabel } from "./UseCaseLabel.ts";

export const mdComponents = {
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
