# AiM for TYPO3

AiM is the central AI layer for TYPO3. An extension describes what it needs,
AiM picks the provider and model, enforces the rules, and logs what it cost.
Nothing about a provider, a key or a model lives in the calling extension.

![The AiM Request Log, listing what every AI request cost, which provider answered it and how it was graded](Images/request-log-dark.png)

## Compatibility

TYPO3 v12.4 LTS, v13.4 LTS, and v14, PHP 8.1+.

Release notes, including important upgrade notes, live in the [changelog](../CHANGELOG.md).

## Contents

| Chapter | What It Covers |
|---|---|
| [Introduction](Introduction.md) | What AiM is and why it exists, without the code. Start here if you are deciding whether to use it. |
| [Configuring a Provider](ProviderConfiguration.md) | Every field of a provider configuration, worked examples per provider shape, site settings, and registering a provider AiM does not know. |
| [Using AiM From Your Extension](Usage.md) | The proxy API, the fluent builder, direct pipeline access, structured output, tool calling, streaming, and the capabilities you can ask for. |
| [Governance and Access Control](Governance.md) | Credential storage, provider and capability restrictions, budgets, rate limits, privacy levels, and rerouting protection. |
| [Tone of Voice](ToneOfVoice.md) | How the prompt is composed, page-tree fragments and their inheritance, the fragment library, and voice calibration. |
| [The Request Pipeline](Pipeline.md) | Smart routing, LLM grading, the eleven stages, and writing middleware of your own. |
| [Environmental Footprint](EnvironmentalImpact.md) | How the energy and CO₂e estimate of each request is computed, how to calibrate local models, and what it leaves out. |
| [Backend Modules](BackendModules.md) | Providers, Request Log and Prompt Management, the dashboard widgets, and the database tables. |
| [Development](Development.md) | Running the tests, static analysis and coding standards on every supported TYPO3 and PHP version. |

## Where to Start

**Deciding whether to use AiM?** Read the [Introduction](Introduction.md). It
explains what AiM does and why it exists, without the code.

**Setting it up for the first time?** Read
[Configuring a Provider](ProviderConfiguration.md) and add your first provider.

**Adding AI to your own extension?** Read
[Using AiM From Your Extension](Usage.md) for the proxy API, the fluent builder,
and the capabilities you can ask for.
