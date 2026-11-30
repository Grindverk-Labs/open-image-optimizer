# Project
We're working on WordPress plugin to allow administrators/editors to optimize image sizes to improve site performance.
This was mostly vibe-coded so I want to review and potentially refactor. My previous experiences with vibe-coding produced functional code, but it was often bloated and difficult to maintin. My spot-check reviews of this code base look pretty clean and don't have AI-fingerprints everywhere. But I have not really dug into the JavaScript yet.

## Refactoring/Optimization
I reviewed the recent literature on using AI for refactoring and cleaning up code bases. The reviews were pretty bleak. Often the AI just failed.

So we're going to build our own process and develop some a strategy, prompts, and tooling to assure success.

## Draft plan
### Phase 0: Plan and research
#### Step 1: 
 - Review this document and develop a plan.
 - Deliverable: plan doc
#### Step 2:
 - Research online to see if there existing tools that would support the plan of if existing tools show why our plan is not viable
 - Deliverable: research doc, summary, and recommendations
  


### Phase 1: Analysis
#### Step 1: 
 - Prompt development. For each point in Phase 1, Step 2, develop a prompt to perform the analysis and create the deliverable
 - Deliverable: prompts for each Step 2 point
  
#### Step 2: Large-scale analysis. Deliverable: summary document and possibly diagrams
 1. Metrics: how many functions, objects, data structures, source code files, third-party libraries, etc.
 2. Classify
  - Our code:
    - identify functions that are never called or largely duplicate work, data stuctures that seem duplicative, identify large files with many objects or small files that should be grouped
    - Third-party code
      - libraries that are no longer being used
      - libraries that are not current or have security advisories
  - Tests
    - Identify test will always/never fail
    - Identify test where the results aren't meaningful
    - Identify tests that are never called
  - Build tools
    - Make sure any third-party tools are up-to-date
    - Review the build process to make sure all the parts are necessary
  - We don't need complete analysis in this step just flag what deserves deeper investigation. 
  - Create a summary document and map the relationships of objects/functions
 3. Code review: Organization. Review the functions and files identified in point 2 and create recommendations on how they should be organized: create more reusable objects? Group more things together into larger objects?

### Phase 3: Create refactoring plan
- Based on the analysis and findings in the previous phases create recommendations on how/if the codebase should be refactored.
- Back-and-for review with the human to lock down the recommendations.
- Build tools or fetch existing ones to help with the refactoring process
- Write up detailed plan(s) for the refactor
- Develop prompts for the refactor

### Phase 4: Refactor
- Draft an implementation plan that execute each refactoring step and then have it reviewed by humans and other agents.