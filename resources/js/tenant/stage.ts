/** The stages of a company, in order. Kept the same as Pipeline::STAGES on the server, plus "lost". */
export const WHERE: [string, string][] = [['new', 'Found'], ['qualified', 'Approved, a good fit'], ['contacted', 'Contacted'], ['replied', 'Replied'], ['opportunity', 'Opportunity, an order is possible'], ['won', 'Won'], ['lost', 'Lost']];
export const TABS: [string, string][] = [['Companies', '/leads'], ['Stages', '/leads/stages'], ['Ideal customers', '/leads/ideal'], ['Score', '/leads/score'], ['Results', '/leads/results']];
